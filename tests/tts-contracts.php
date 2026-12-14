<?php

/**
 * Offline text-to-speech contract tests for /audio/speech/models and /audio/speech.
 */

declare(strict_types=1);

namespace WordPress\OpenRouterAiProvider\Tests;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\OpenRouterAiProvider\Models\OpenRouterTextToSpeechConversionModel;
use WordPress\OpenRouterAiProvider\Provider\OpenRouterProvider;

require __DIR__ . '/harness.php';

class TtsFixtureTransport implements HttpTransporterInterface
{
    /** @var list<Request> */
    public array $requests = [];
    /** @var list<Response> */
    public array $speechResponses = [];

    public function send(Request $request, ?RequestOptions $options = null): Response
    {
        $this->requests[] = $request;
        $uri = $request->getUri();
        if (strpos($uri, '/audio/speech/models') !== false) {
            return new Response(200, ['Content-Type' => ['application/json']], (string) json_encode([
                'data' => [
                    [
                        'id' => 'fixture/unknown-voice-tts',
                        'name' => 'Unknown Voice TTS',
                        'output_modalities' => [[
                            'type' => 'speech',
                            'supported_parameters' => [
                                'response_format' => ['type' => 'enum', 'values' => ['mp3', 'pcm']],
                                'voice' => ['type' => 'unknown'],
                            ],
                        ]],
                    ],
                    [
                        'id' => 'fixture/wav-only-tts',
                        'name' => 'WAV Only TTS',
                        'output_modalities' => [[
                            'type' => 'speech',
                            'supported_parameters' => [
                                'response_format' => ['type' => 'enum', 'values' => ['pcm', 'wav']],
                                'voice' => ['type' => 'enum', 'values' => ['Zephyr', 'Puck']],
                            ],
                        ]],
                    ],
                    [
                        'id' => 'fixture/mp3-enum-tts',
                        'name' => 'MP3 Enum TTS',
                        'output_modalities' => [[
                            'type' => 'speech',
                            'supported_parameters' => [
                                'response_format' => ['type' => 'enum', 'values' => ['mp3', 'pcm']],
                                'voice' => ['type' => 'enum', 'values' => ['george', 'sarah']],
                            ],
                        ]],
                    ],
                ],
            ]));
        }
        if (strpos($uri, '/models') !== false) {
            return new Response(200, ['Content-Type' => ['application/json']], (string) json_encode([
                'data' => [
                    ['id' => 'fixture/text-model', 'name' => 'Text Model'],
                ],
            ]));
        }
        if ($this->speechResponses !== []) {
            return array_shift($this->speechResponses);
        }
        return new Response(200, ['Content-Type' => ['audio/mpeg'], 'X-Generation-Id' => ['gen-tts-1']], 'ID3-fake-mp3-bytes');
    }
}

function ttsRegistry(TtsFixtureTransport $transport): \WordPress\AiClient\Providers\ProviderRegistry
{
    $registry = new \WordPress\AiClient\Providers\ProviderRegistry();
    $registry->setHttpTransporter($transport);
    $registry->registerProvider(OpenRouterProvider::class);
    $registry->setProviderRequestAuthentication('openrouter', new ApiKeyRequestAuthentication('fixture-key'));
    return $registry;
}

$tests = [
    'speech models are discovered from /audio/speech/models with MP3+enum models prioritized' => static function (): void {
        $transport = new TtsFixtureTransport();
        ttsRegistry($transport);
        $models = OpenRouterProvider::modelMetadataDirectory()->listModelMetadata();
        $ttsIds = [];
        foreach ($models as $m) {
            foreach ($m->getSupportedCapabilities() as $cap) {
                if ($cap->isTextToSpeechConversion()) {
                    $ttsIds[] = $m->getId();
                }
            }
        }
        expectSame(
            ['fixture/mp3-enum-tts', 'fixture/unknown-voice-tts', 'fixture/wav-only-tts'],
            $ttsIds,
            'MP3 + published enum voice model should be ordered first.'
        );
    },
    'SDK prompt builder selects speech model with inline MP3 and voice and parses binary response' => static function (): void {
        $transport = new TtsFixtureTransport();
        $registry = ttsRegistry($transport);
        $config = new ModelConfig();
        $config->setOutputFileType(FileTypeEnum::inline());
        $config->setOutputMimeType('audio/mpeg');
        $config->setOutputSpeechVoice('sarah');
        $result = AiClient::prompt('Hello from WordPress.', $registry)
            ->usingProvider('openrouter')
            ->usingModelConfig($config)
            ->convertTextToSpeechResult();

        expectSame('gen-tts-1', $result->getId(), 'X-Generation-Id preserved');
        expectSame('fixture/mp3-enum-tts', $result->getModelMetadata()->getId(), 'Matched speech model');
        $file = $result->toAudioFile();
        expectSame('audio/mpeg', $file->getMimeType(), 'Audio MIME type preserved');
        expectSame('ID3-fake-mp3-bytes', base64_decode((string) $file->getBase64Data(), true), 'Audio bytes decoded intact');

        $speechReq = $transport->requests[count($transport->requests) - 1];
        expectSame('https://openrouter.ai/api/v1/audio/speech', $speechReq->getUri(), 'Posted to /audio/speech');
        expectSame([
            'model' => 'fixture/mp3-enum-tts',
            'input' => 'Hello from WordPress.',
            'response_format' => 'mp3',
            'voice' => 'sarah',
        ], $speechReq->getData(), 'Speech request payload');
    },
    'omitted voice falls back to the first published voice on the model' => static function (): void {
        $transport = new TtsFixtureTransport();
        $registry = ttsRegistry($transport);
        $result = AiClient::prompt('Default voice test.', $registry)
            ->usingProvider('openrouter')
            ->asOutputFileType(FileTypeEnum::inline())
            ->convertTextToSpeechResult();

        expectSame('fixture/mp3-enum-tts', $result->getModelMetadata()->getId(), 'First MP3+enum model selected');
        $speechReq = $transport->requests[count($transport->requests) - 1];
        expectSame('george', $speechReq->getData()['voice'] ?? null, 'First published voice used as default');
        expectSame('mp3', $speechReq->getData()['response_format'] ?? null, 'Default format is mp3');
    },
    'unsupported speech config, remote file type, non-text prompt, and JSON error body are rejected' => static function (): void {
        $transport = new TtsFixtureTransport();
        $registry = ttsRegistry($transport);
        $model = $registry->getProviderModel('openrouter', 'fixture/mp3-enum-tts');
        expectSame(true, $model instanceof OpenRouterTextToSpeechConversionModel, 'Routed to TTS model class');

        // Remote output file type rejected.
        $config = new ModelConfig();
        $config->setOutputFileType(FileTypeEnum::remote());
        $model->setConfig($config);
        $caught = false;
        try {
            $model->convertTextToSpeechResult([new Message(MessageRoleEnum::user(), [new MessagePart('Hi')])]);
        } catch (InvalidArgumentException $e) {
            $caught = true;
        }
        expectSame(true, $caught, 'Remote outputFileType rejected');

        // Non-text prompt part rejected.
        $model->setConfig(new ModelConfig());
        $caught = false;
        try {
            $model->convertTextToSpeechResult([new Message(MessageRoleEnum::user(), [new MessagePart(new File('data:image/png;base64,YQ==', 'image/png'))])]);
        } catch (InvalidArgumentException $e) {
            $caught = true;
        }
        expectSame(true, $caught, 'Non-text prompt rejected');

        // JSON response on 200 rejected as invalid audio data.
        $transport->speechResponses = [new Response(200, ['Content-Type' => ['application/json']], '{"error":"bad"}')];
        $caught = false;
        try {
            $model->convertTextToSpeechResult([new Message(MessageRoleEnum::user(), [new MessagePart('Hi')])]);
        } catch (ResponseException $e) {
            $caught = true;
        }
        expectSame(true, $caught, 'JSON body rejected');
    },
];

runTests($tests);

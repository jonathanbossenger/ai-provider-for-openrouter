<?php

declare(strict_types=1);

namespace WordPress\OpenRouterAiProvider\Models;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\TextToSpeechConversion\Contracts\TextToSpeechConversionModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\OpenRouterAiProvider\Provider\OpenRouterProvider;

/**
 * Synchronous text-to-speech conversion over OpenRouter's /api/v1/audio/speech endpoint.
 *
 * @since 1.2.0
 */
class OpenRouterTextToSpeechConversionModel extends AbstractApiBasedModel implements TextToSpeechConversionModelInterface
{
    /** @var array<string, string> Map from audio MIME types to OpenRouter response_format values. */
    private const MIME_TO_FORMAT = [
        'audio/mpeg' => 'mp3',
        'audio/mp3' => 'mp3',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/pcm' => 'pcm',
        'audio/l16' => 'pcm',
    ];

    /** @var array<string, string> Map from OpenRouter response_format values to canonical audio MIME types. */
    private const FORMAT_TO_MIME = [
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'pcm' => 'audio/pcm',
    ];

    /**
     * {@inheritDoc}
     *
     * @since 1.2.0
     */
    public function convertTextToSpeechResult(array $prompt): GenerativeAiResult
    {
        $params = $this->prepareConvertTextToSpeechParams($prompt);
        $request = new Request(
            HttpMethodEnum::POST(),
            OpenRouterProvider::url('audio/speech'),
            [
                'Content-Type' => 'application/json',
                'Accept' => 'audio/*',
            ],
            $params,
            $this->getRequestOptions()
        );
        $request = $this->getRequestAuthentication()->authenticateRequest($request);
        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        $requestedFormat = is_string($params['response_format'] ?? null) ? $params['response_format'] : 'mp3';
        return $this->parseSpeechResponseToGenerativeAiResult($response, $requestedFormat);
    }

    /**
     * Validates prompt and config and builds the /audio/speech request payload.
     *
     * @since 1.2.0
     *
     * @param list<Message> $prompt Prompt messages.
     * @return array<string, mixed> Request parameters.
     */
    protected function prepareConvertTextToSpeechParams(array $prompt): array
    {
        $config = $this->getConfig();
        $allowedKeys = ['outputModalities', 'outputFileType', 'outputMimeType', 'outputSpeechVoice', 'customOptions'];
        foreach ($config->toArray() as $key => $value) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new InvalidArgumentException('Unsupported text-to-speech configuration: ' . $key . '.');
            }
        }

        $outputModalities = $config->getOutputModalities();
        if (
            $outputModalities !== null
            && (!array_is_list($outputModalities) || count($outputModalities) !== 1 || !$outputModalities[0]->isAudio())
        ) {
            throw new InvalidArgumentException('The text-to-speech route supports only audio output.');
        }

        $outputFileType = $config->getOutputFileType();
        if ($outputFileType !== null && !$outputFileType->isInline()) {
            throw new InvalidArgumentException('The text-to-speech route supports only inline output files.');
        }

        $input = $this->extractPromptText($prompt);
        $responseFormat = $this->resolveResponseFormat($config->getOutputMimeType());
        $voice = $this->resolveVoice($config->getOutputSpeechVoice());
        $custom = $this->validateSpeechCustomOptions($config->getCustomOptions());

        $params = [
            'model' => $this->metadata()->getId(),
            'input' => $input,
            'response_format' => $responseFormat,
        ];
        if ($voice !== null) {
            $params['voice'] = $voice;
        }

        return array_merge($params, $custom);
    }

    /**
     * Extracts text content from the prompt messages.
     *
     * @since 1.2.0
     *
     * @param list<Message> $prompt Prompt messages.
     * @return string Nonempty input text.
     */
    private function extractPromptText(array $prompt): string
    {
        if (!array_is_list($prompt) || $prompt === []) {
            throw new InvalidArgumentException('The text-to-speech prompt must be a nonempty message list.');
        }
        $segments = [];
        foreach ($prompt as $message) {
            foreach ($message->getParts() as $part) {
                if (!$part->getChannel()->isContent()) {
                    throw new InvalidArgumentException('Unsupported text-to-speech prompt channel.');
                }
                if (!$part->getType()->isText()) {
                    throw new InvalidArgumentException('The text-to-speech prompt supports text parts only.');
                }
                $text = $part->getText();
                if ($text !== null && $text !== '') {
                    $segments[] = $text;
                }
            }
        }
        if ($segments === []) {
            throw new InvalidArgumentException('The text-to-speech prompt requires nonempty text.');
        }
        return implode("\n\n", $segments);
    }

    /**
     * Maps requested MIME type (or model default) to an OpenRouter response_format.
     *
     * @since 1.2.0
     *
     * @param string|null $mimeType Requested MIME type.
     * @return string OpenRouter response_format value.
     */
    private function resolveResponseFormat(?string $mimeType): string
    {
        if ($mimeType !== null) {
            $normalized = strtolower(trim($mimeType));
            if (!isset(self::MIME_TO_FORMAT[$normalized])) {
                throw new InvalidArgumentException('Unsupported text-to-speech MIME type: ' . $mimeType . '.');
            }
            $supportedMimes = $this->getSupportedOptionValues('outputMimeType');
            if ($supportedMimes !== null && !in_array($normalized, $supportedMimes, true)) {
                throw new InvalidArgumentException(
                    'Selected OpenRouter speech model does not support MIME type: ' . $mimeType . '.'
                );
            }
            return self::MIME_TO_FORMAT[$normalized];
        }

        $supportedMimes = $this->getSupportedOptionValues('outputMimeType');
        if ($supportedMimes !== null && $supportedMimes !== []) {
            if (in_array('audio/mpeg', $supportedMimes, true)) {
                return 'mp3';
            }
            $first = strtolower((string) $supportedMimes[0]);
            if (isset(self::MIME_TO_FORMAT[$first])) {
                return self::MIME_TO_FORMAT[$first];
            }
        }
        return 'mp3';
    }

    /**
     * Resolves requested voice or falls back to the model's first published voice.
     *
     * @since 1.2.0
     *
     * @param string|null $voice Requested voice identifier.
     * @return string|null Voice identifier, or null when none is specified or published.
     */
    private function resolveVoice(?string $voice): ?string
    {
        $supportedVoices = $this->getSupportedOptionValues('outputSpeechVoice');
        if ($voice !== null && $voice !== '') {
            if ($supportedVoices !== null && !in_array($voice, $supportedVoices, true)) {
                throw new InvalidArgumentException(
                    'Selected OpenRouter speech model does not support voice: ' . $voice . '.'
                );
            }
            return $voice;
        }
        if ($supportedVoices !== null && $supportedVoices !== [] && is_string($supportedVoices[0])) {
            return $supportedVoices[0];
        }
        return null;
    }

    /**
     * Validates allowlisted custom options for /audio/speech.
     *
     * @since 1.2.0
     *
     * @param array<string, mixed> $custom Custom options.
     * @return array<string, mixed> Validated options.
     */
    private function validateSpeechCustomOptions(array $custom): array
    {
        foreach ($custom as $key => $value) {
            if ($key === 'speed' && (is_int($value) || is_float($value)) && $value > 0) {
                continue;
            }
            if (($key === 'instructions' || $key === 'user') && is_string($value) && $value !== '') {
                continue;
            }
            if ($key === 'provider' && is_array($value) && !array_is_list($value)) {
                continue;
            }
            throw new InvalidArgumentException('Unsupported or conflicting text-to-speech custom option: ' . $key . '.');
        }
        return $custom;
    }

    /**
     * Parses a binary audio response from /audio/speech into a GenerativeAiResult.
     *
     * @since 1.2.0
     *
     * @param Response $response HTTP response.
     * @param string $requestedFormat Requested OpenRouter response_format.
     * @return GenerativeAiResult Result containing the inline audio File.
     */
    protected function parseSpeechResponseToGenerativeAiResult(Response $response, string $requestedFormat): GenerativeAiResult
    {
        $body = $response->getBody();
        if (!is_string($body) || $body === '') {
            throw ResponseException::fromInvalidData(
                $this->providerMetadata()->getName(),
                'body',
                'Expected nonempty audio bytes from /audio/speech.'
            );
        }

        $contentType = $response->getHeaderAsString('Content-Type') ?? '';
        $headerMime = strtolower(trim(explode(';', $contentType)[0]));
        if (strpos($headerMime, 'application/json') === 0 || strpos($headerMime, 'text/') === 0) {
            throw ResponseException::fromInvalidData(
                $this->providerMetadata()->getName(),
                'Content-Type',
                'Expected audio bytes from /audio/speech, received ' . $headerMime . '.'
            );
        }

        $mime = strpos($headerMime, 'audio/') === 0
            ? $headerMime
            : (self::FORMAT_TO_MIME[$requestedFormat] ?? 'audio/mpeg');

        $file = new File('data:' . $mime . ';base64,' . base64_encode($body), $mime);
        $message = new Message(MessageRoleEnum::model(), [new MessagePart($file)]);
        $candidate = new Candidate($message, FinishReasonEnum::stop());

        $generationId = $response->getHeaderAsString('X-Generation-Id');
        $id = is_string($generationId) ? $generationId : '';

        return new GenerativeAiResult(
            $id,
            [$candidate],
            new TokenUsage(0, 0, 0),
            $this->providerMetadata(),
            $this->metadata(),
            []
        );
    }

    /**
     * Returns supported values for a named option on this model, or null if unbounded/absent.
     *
     * @since 1.2.0
     *
     * @param string $optionName Option enum value.
     * @return list<mixed>|null
     */
    private function getSupportedOptionValues(string $optionName): ?array
    {
        foreach ($this->metadata()->getSupportedOptions() as $option) {
            if ($option->getName()->value === $optionName) {
                return $option->getSupportedValues();
            }
        }
        return null;
    }
}

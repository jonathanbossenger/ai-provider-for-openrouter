<?php

/** Offline integration contracts; all HTTP responses below are synthetic fixtures. */
declare(strict_types=1);

namespace WordPress\OpenRouterAiProvider\Tests;

use RuntimeException;
use Psr\SimpleCache\CacheInterface;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Builders\PromptBuilder;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\ProviderRegistry;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;
use WordPress\AiClient\Tools\DTO\FunctionResponse;
use WordPress\OpenRouterAiProvider\Models\OpenRouterTextGenerationModel;
use WordPress\OpenRouterAiProvider\Metadata\OpenRouterModelMetadataDirectory;
use WordPress\OpenRouterAiProvider\Provider\OpenRouterProvider;

require __DIR__ . '/harness.php';

function fixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__ . '/fixtures/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
}

class FixtureTransport implements HttpTransporterInterface
{
    public array $requests = [];
    public array $responses = [];

    public function send(Request $request, ?RequestOptions $options = null): Response
    {
        if ($request->getUri() === OpenRouterProvider::url('/models')) {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode(fixture('models')));
        }
        expectSame(OpenRouterProvider::url('/chat/completions'), $request->getUri(), 'Only text route allowed');
        $this->requests[] = $request;
        $response = array_shift($this->responses) ?? fixture('text-response');
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($response));
    }
}

class MalformedModelsTransport extends FixtureTransport
{
    public function send(Request $request, ?RequestOptions $options = null): Response
    {
        $this->requests[] = $request;
        return new Response(200, ['Content-Type' => 'application/json'], '{"models":[]}');
    }
}

class MixedModelsTransport extends FixtureTransport
{
    public function send(Request $request, ?RequestOptions $options = null): Response
    {
        $this->requests[] = $request;
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['data' => [
            ['name' => 'Missing ID'], ['id' => ''], ['id' => 7],
            ['id' => 'fixture/discovered'],
        ]]));
    }
}

class SerializedFixtureCache implements CacheInterface
{
    private array $values = [];

    public function get($key, $default = null)
    {
        return isset($this->values[$key]) ? unserialize($this->values[$key]) : $default;
    }

    public function set($key, $value, $ttl = null)
    {
        $this->values[$key] = serialize($value);
        return true;
    }

    public function delete($key)
    {
        unset($this->values[$key]);
        return true;
    }

    public function clear()
    {
        $this->values = [];
        return true;
    }

    public function getMultiple($keys, $default = null)
    {
        $values = [];
        foreach ($keys as $key) { $values[$key] = $this->get($key, $default); }
        return $values;
    }

    public function setMultiple($values, $ttl = null)
    {
        foreach ($values as $key => $value) { $this->set($key, $value, $ttl); }
        return true;
    }

    public function deleteMultiple($keys)
    {
        foreach ($keys as $key) { $this->delete($key); }
        return true;
    }

    public function has($key)
    {
        return isset($this->values[$key]);
    }
}

class SerializedCacheFixtureTransport extends FixtureTransport
{
    public int $modelsRequests = 0;

    public function send(Request $request, ?RequestOptions $options = null): Response
    {
        if ($request->getUri() === OpenRouterProvider::url('/models')) {
            $this->modelsRequests++;
            return new Response(200, ['Content-Type' => 'application/json'], json_encode(fixture('image-models')));
        }
        $this->requests[] = $request;
        $data = $request->getData();
        if (in_array('image', $data['modalities'] ?? [], true)) {
            $response = fixture('image-response');
            $response['choices'][0]['message']['images'][1]['image_url']['url'] =
                $response['choices'][0]['message']['images'][0]['image_url']['url'];
        } else {
            $response = fixture('text-response');
        }
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($response));
    }
}

function registry(FixtureTransport $transport): ProviderRegistry
{
    $registry = new ProviderRegistry();
    $registry->setHttpTransporter($transport);
    $registry->registerProvider(OpenRouterProvider::class);
    $registry->setProviderRequestAuthentication('openrouter', new ApiKeyRequestAuthentication('offline-fixture-not-a-key'));
    return $registry;
}

function directModel(array $extra, ModelConfig $config, FixtureTransport $transport): OpenRouterTextGenerationModel
{
    $model = new OpenRouterTextGenerationModel(metadata($extra), OpenRouterProvider::metadata());
    $model->setConfig($config);
    $model->setHttpTransporter($transport);
    $model->setRequestAuthentication(new ApiKeyRequestAuthentication('offline-fixture-not-a-key'));
    return $model;
}

function schemaConfig(?array $schema = null): ModelConfig
{
    $config = new ModelConfig();
    $config->setOutputSchema($schema ?? fixture('schema'));
    return $config;
}

function declaration(): FunctionDeclaration
{
    return new FunctionDeclaration('lookup', 'Look up a query', [
        'type' => 'object', 'properties' => ['query' => ['type' => 'string']],
        'required' => ['query'], 'additionalProperties' => false,
    ]);
}

function assertSchemaPayload(array $payload, ?bool $strict = null, string $name = 'response'): void
{
    expectSame('json_schema', $payload['response_format']['type'] ?? null, 'Schema type');
    $expected = ['name' => $name, 'schema' => fixture('schema')];
    if ($strict !== null) { $expected['strict'] = $strict; }
    expectSame($expected, $payload['response_format']['json_schema'] ?? null, 'Complete schema envelope');
    expectSame(true, $payload['provider']['require_parameters'] ?? null, 'Endpoint support requirement');
}

function rejectBeforeTransport(array $extra, ModelConfig $config, string $reason, ?array $messages = null): void
{
    $transport = new FixtureTransport();
    $model = directModel($extra, $config, $transport);
    expectThrows(static function () use ($model, $messages): void {
        $model->generateTextResult($messages ?? prompt());
    }, $reason);
    expectSame([], $transport->requests, 'Rejected before transport');
}

$tests = [
    'serialized metadata cache keeps normal registry text image and combined payloads selectable' => static function (): void {
        $previousCache = AiClient::getCache();
        AiClient::setCache(new SerializedFixtureCache());
        try {
            $transport = new SerializedCacheFixtureTransport();
            $registry = registry($transport);
            (new PromptBuilder($registry, 'warm cache'))->usingProvider('openrouter')
                ->usingModelPreference('fixture/text')->generateTextResult();
            expectSame(1, $transport->modelsRequests, 'One model discovery request warms the cache');

            (new PromptBuilder($registry, 'JSON please'))->usingProvider('openrouter')
                ->usingModelPreference('fixture/text')->asJsonResponse(fixture('schema'))->generateTextResult();
            expectSame('json_schema', $transport->requests[1]->getData()['response_format']['type'], 'Text schema payload after cache read');

            (new PromptBuilder($registry, 'draw a tree'))->usingProvider('openrouter')
                ->usingModelPreference('fixture/dual')->asOutputFileType(FileTypeEnum::inline())
                ->generateImageResult();
            expectSame(['text', 'image'], $transport->requests[2]->getData()['modalities'], 'Image route selected after cache read');

            (new PromptBuilder($registry, 'answer'))->usingProvider('openrouter')
                ->usingModelPreference('fixture/dual')->usingFunctionDeclarations(declaration())
                ->asJsonResponse(fixture('schema'))->generateTextResult();
            $combined = $transport->requests[3]->getData();
            expectSame('lookup', $combined['tools'][0]['function']['name'], 'Combined tools survive cache read');
            expectSame('json_schema', $combined['response_format']['type'], 'Combined schema survives cache read');
            expectSame(1, $transport->modelsRequests, 'Persistent cache avoids another models request');
        } finally {
            AiClient::setCache($previousCache);
        }
    },
    'Roberto combined as_json_response equivalent selects vision model and sends full contract' => static function (): void {
        $transport = new FixtureTransport();
        $builder = (new PromptBuilder(registry($transport), 'hello'))
            ->usingProvider('openrouter')->usingModelPreference('fixture/vision')
            ->usingSystemInstruction('Return an answer after looking up the query.')
            ->usingFunctionDeclarations(declaration())->asJsonResponse(fixture('schema'));
        $result = $builder->generateTextResult();
        expectSame('fixture/vision', $result->getModelMetadata()->getId(), 'Intended model selected');
        expectSame('{"answer":"hello"}', $result->toText(), 'Actual output parsed');
        expectSame(1, count($transport->requests), 'Single request, no fallback');
        $payload = $transport->requests[0]->getData();
        expectSame('fixture/vision', $payload['model'], 'Selected model sent');
        expectSame('system', $payload['messages'][0]['role'], 'System instruction serialized');
        expectSame('Return an answer after looking up the query.', $payload['messages'][0]['content'][0]['text'], 'System text');
        expectSame([['type' => 'function', 'function' => declaration()->toArray()]], $payload['tools'], 'Tools serialized');
        assertSchemaPayload($payload);
    },
    'combined asOutputSchema and direct usingModelConfig paths' => static function (): void {
        foreach (['schema-builder', 'direct-config'] as $path) {
            $transport = new FixtureTransport();
            $builder = (new PromptBuilder(registry($transport), 'hello'))->usingProvider('openrouter')
                ->usingModelPreference('fixture/vision');
            if ($path === 'schema-builder') {
                $builder->usingSystemInstruction('system')->usingFunctionDeclarations(declaration())
                    ->asOutputSchema(fixture('schema'));
            } else {
                $config = schemaConfig();
                $config->setSystemInstruction('system');
                $config->setFunctionDeclarations([declaration()]);
                $builder->usingModelConfig($config);
            }
            $result = $builder->generateTextResult();
            expectSame('fixture/vision', $result->getModelMetadata()->getId(), 'Combined selection');
            $payload = $transport->requests[0]->getData();
            expectSame('system', $payload['messages'][0]['content'][0]['text'], 'System text');
            expectSame('lookup', $payload['tools'][0]['function']['name'], 'Tool name');
            assertSchemaPayload($payload);
        }
    },
    'raw schema direct config with implicit MIME uses default envelope' => static function (): void {
        $config = schemaConfig();
        expectSame('application/json', $config->getOutputMimeType(), 'Pinned SDK default MIME');
        assertSchemaPayload(requestParams(metadata(['supported_parameters' => ['structured_outputs']]), $config));
    },
    'schema with truly unset MIME still sends schema' => static function (): void {
        $config = new class extends ModelConfig {
            public function getOutputMimeType(): ?string { return null; }
        };
        $config->setOutputSchema(fixture('schema'));
        assertSchemaPayload(requestParams(metadata(['supported_parameters' => ['structured_outputs']]), $config));
    },
    'omitted and explicit strict values retain caller name and schema' => static function (): void {
        foreach ([null, false, true] as $strict) {
            $envelope = ['name' => 'answer', 'schema' => fixture('schema')];
            if ($strict !== null) { $envelope['strict'] = $strict; }
            $transport = new FixtureTransport();
            directModel(['supported_parameters' => ['structured_outputs']], schemaConfig($envelope), $transport)
                ->generateTextResult(prompt());
            $payload = json_decode($transport->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
            assertSchemaPayload($payload, $strict, 'answer');
        }
    },
    'raw schema optional fields survive the actual JSON request' => static function (): void {
        $schema = fixture('schema');
        $schema['title'] = 'Answer contract';
        $schema['description'] = 'Human-readable answer';
        $schema['properties']['answer']['description'] = 'The concise answer';
        $config = new ModelConfig();
        $config->setOutputSchema($schema);
        $transport = new FixtureTransport();
        directModel(['supported_parameters' => ['structured_outputs']], $config, $transport)->generateTextResult(prompt());
        $body = json_decode($transport->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        expectSame(['name' => 'response', 'schema' => $schema], $body['response_format']['json_schema'], 'Optional schema fields retained without invented strict');
    },
    'optional answer property with strict false survives a real encoded request' => static function (): void {
        $schema = [
            'type' => 'object',
            'properties' => [
                'answer' => ['type' => 'string'],
                'note' => ['type' => 'string', 'description' => 'Include only when useful'],
            ],
            'required' => ['answer'],
            'additionalProperties' => false,
        ];
        $config = schemaConfig(['name' => 'optional_answer', 'schema' => $schema, 'strict' => false]);
        $transport = new FixtureTransport();
        directModel(['supported_parameters' => ['structured_outputs']], $config, $transport)
            ->generateTextResult(prompt());
        $wire = json_decode($transport->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        expectSame(['name' => 'optional_answer', 'schema' => $schema, 'strict' => false],
            $wire['response_format']['json_schema'], 'Optional note remains outside required and strict false remains false');
        expectSame(true, $wire['provider']['require_parameters'], 'Endpoint guard on optional schema');
    },
    'schema merges provider preferences without weakening endpoint guard' => static function (): void {
        $config = schemaConfig();
        $config->setCustomOptions(['provider' => ['order' => ['FixtureEndpoint'], 'allow_fallbacks' => false, 'sort' => 'price']]);
        $payload = requestParams(metadata(['supported_parameters' => ['structured_outputs']]), $config);
        assertSchemaPayload($payload);
        expectSame(['order' => ['FixtureEndpoint'], 'allow_fallbacks' => false, 'sort' => 'price', 'require_parameters' => true], $payload['provider'], 'Preferences retained');
    },
    'tools-only metadata selects and serializes declarations' => static function (): void {
        $config = new ModelConfig();
        $config->setFunctionDeclarations([declaration()]);
        $model = metadata(['supported_parameters' => ['tools']]);
        expectSame(true, isSelected($model, $config), 'Tools-only selected');
        expectSame('lookup', requestParams($model, $config)['tools'][0]['function']['name'], 'Tool serialized');
        expectSame(false, isSelected($model, schemaConfig()), 'Not schema capable');
    },
    'JSON-only response_format and structured_outputs each support JSON object mode' => static function (): void {
        foreach (['response_format', 'structured_outputs'] as $parameter) {
            $config = new ModelConfig();
            $config->setOutputMimeType('application/json');
            $model = metadata(['supported_parameters' => [$parameter]]);
            expectSame(true, isSelected($model, $config), 'JSON selected');
            expectSame(['type' => 'json_object'], requestParams($model, $config)['response_format'], 'JSON mode');
        }
    },
    'response_format does not select schema or permit direct schema bypass' => static function (): void {
        $config = schemaConfig();
        expectSame(false, isSelected(metadata(['supported_parameters' => ['response_format']]), $config), 'Schema selection denied');
        rejectBeforeTransport(['supported_parameters' => ['response_format']], $config, 'does not support');
    },
    'explicit incompatible schema MIME fails rather than dropping schema' => static function (): void {
        foreach (['text/plain', 'image/png', 'application/xml'] as $mime) {
            $config = new ModelConfig();
            $config->setOutputMimeType($mime);
            $config->setOutputSchema(fixture('schema'));
            rejectBeforeTransport(['supported_parameters' => ['structured_outputs']], $config, 'application/json');
        }
    },
    'ordinary text MIME remains selectable with missing advanced metadata' => static function (): void {
        $config = new ModelConfig();
        $config->setOutputMimeType('text/plain');
        $model = metadata();
        expectSame(true, isSelected($model, $config), 'Plain text selected');
        expectSame(false, array_key_exists('response_format', requestParams($model, $config)), 'No JSON format');
    },
    'tools output parsing and response-to-second-request round trip' => static function (): void {
        $transport = new FixtureTransport();
        $transport->responses = [fixture('tool-response'), fixture('text-response')];
        $config = new ModelConfig();
        $config->setFunctionDeclarations([declaration()]);
        $model = directModel(['supported_parameters' => ['tools']], $config, $transport);
        $result = $model->generateTextResult(prompt());
        $candidate = $result->getCandidates()[0];
        expectSame(true, $candidate->getFinishReason()->isToolCalls(), 'Tool finish reason');
        $assistant = $candidate->getMessage();
        $call = $assistant->getParts()[0]->getFunctionCall();
        expectSame('call_fixture', $call->getId(), 'Call ID');
        expectSame('lookup', $call->getName(), 'Call name');
        expectSame(['query' => 'hello'], $call->getArgs(), 'Parsed arguments');
        $messages = array_merge(prompt(), [$assistant, new Message(MessageRoleEnum::user(), [
            new MessagePart(new FunctionResponse($call->getId(), $call->getName(), ['answer' => 'hello'])),
        ])]);
        $next = $model->generateTextResult($messages);
        $payload = $transport->requests[1]->getData();
        expectSame('assistant', $payload['messages'][1]['role'], 'Assistant role');
        expectSame([['type' => 'function', 'id' => 'call_fixture', 'function' => ['name' => 'lookup', 'arguments' => '{"query":"hello"}']]], $payload['messages'][1]['tool_calls'], 'Call encoded back');
        expectSame(['role' => 'tool', 'content' => '{"answer":"hello"}', 'tool_call_id' => 'call_fixture'], $payload['messages'][2], 'Tool response encoded');
        expectSame('{"answer":"hello"}', $next->toText(), 'Next text parsed');
    },
    'parallel multi-part function responses split into individual tool messages' => static function (): void {
        $transport = new FixtureTransport();
        $transport->responses = [fixture('text-response')];
        $config = new ModelConfig();
        $config->setFunctionDeclarations([declaration()]);
        $model = directModel(['supported_parameters' => ['tools']], $config, $transport);

        $messages = [
            new Message(MessageRoleEnum::user(), [new MessagePart('Check two things.')]),
            new Message(MessageRoleEnum::user(), [
                new MessagePart(new FunctionResponse('call_1', 'lookup', ['a' => 1])),
                new MessagePart(new FunctionResponse('call_2', 'lookup', ['b' => 2])),
            ]),
        ];
        $next = $model->generateTextResult($messages);
        $payload = $transport->requests[0]->getData();
        expectSame(['role' => 'tool', 'content' => '{"a":1}', 'tool_call_id' => 'call_1'], $payload['messages'][1], 'First tool response encoded');
        expectSame(['role' => 'tool', 'content' => '{"b":2}', 'tool_call_id' => 'call_2'], $payload['messages'][2], 'Second tool response encoded');
        expectSame('{"answer":"hello"}', $next->toText(), 'Final text parsed');
    },
    'parallel function responses without a call ID reject before transport' => static function (): void {
        $config = new ModelConfig();
        $config->setFunctionDeclarations([declaration()]);
        rejectBeforeTransport(
            ['supported_parameters' => ['tools']],
            $config,
            'Each parallel function response requires a call ID.',
            [new Message(MessageRoleEnum::user(), [
                new MessagePart(new FunctionResponse('call_1', 'lookup', ['a' => 1])),
                new MessagePart(new FunctionResponse('', 'lookup', ['b' => 2])),
            ])]
        );
    },
    'function responses mixed with text reject before transport' => static function (): void {
        $config = new ModelConfig();
        $config->setFunctionDeclarations([declaration()]);
        rejectBeforeTransport(
            ['supported_parameters' => ['tools']],
            $config,
            'The API only allows a single function response',
            [new Message(MessageRoleEnum::user(), [
                new MessagePart(new FunctionResponse('call_1', 'lookup', ['a' => 1])),
                new MessagePart(new FunctionResponse('call_2', 'lookup', ['b' => 2])),
                new MessagePart('Summarize both results.'),
            ])]
        );
    },
];

foreach ([false, null, 0, 'true'] as $value) {
    $tests['reject contradictory provider.require_parameters ' . var_export($value, true)] = static function () use ($value): void {
        $config = schemaConfig();
        $config->setCustomOptions(['provider' => ['require_parameters' => $value]]);
        rejectBeforeTransport(['supported_parameters' => ['structured_outputs']], $config, 'require_parameters');
    };
}
foreach (['provider' => 'not-an-object', 'model' => 'other', 'messages' => [], 'tools' => [], 'response_format' => ['type' => 'text'], 'modalities' => ['image'], 'models' => ['other'], 'stream' => true] as $key => $value) {
    $tests['reject custom contract collision ' . $key] = static function () use ($key, $value): void {
        $config = schemaConfig();
        $config->setCustomOptions([$key => $value]);
        rejectBeforeTransport(['supported_parameters' => ['structured_outputs']], $config, $key);
    };
}
foreach (['missing' => [], 'null' => ['supported_parameters' => null], 'string' => ['supported_parameters' => 'tools,structured_outputs'], 'invalid' => ['supported_parameters' => [false, null, 4, [], new \stdClass()]], 'tool_choice-only' => ['supported_parameters' => ['tool_choice']]] as $name => $extra) {
    $tests['malformed/missing advanced evidence rejects tools and schema: ' . $name] = static function () use ($extra): void {
        foreach (['tools', 'schema', 'json'] as $kind) {
            $config = new ModelConfig();
            if ($kind === 'tools') { $config->setFunctionDeclarations([declaration()]); }
            elseif ($kind === 'schema') { $config->setOutputSchema(fixture('schema')); }
            else { $config->setOutputMimeType('application/json'); }
            expectSame(false, isSelected(metadata($extra), $config), 'No invented advanced support');
            rejectBeforeTransport($extra, $config, 'does not support');
        }
    };
}
foreach (['name-only' => ['name' => 'answer'], 'schema-only' => ['schema' => fixture('schema')], 'bad-name' => ['name' => '', 'schema' => fixture('schema')], 'bad-strict' => ['name' => 'answer', 'schema' => fixture('schema'), 'strict' => 'false'], 'bad-schema' => ['name' => 'answer', 'schema' => 'not-schema']] as $name => $envelope) {
    $tests['invalid schema envelope fails locally: ' . $name] = static function () use ($envelope): void {
        rejectBeforeTransport(['supported_parameters' => ['structured_outputs']], schemaConfig($envelope), 'json_schema');
    };
}
foreach (['array-fields' => ['input_modalities' => ['text', 'image'], 'output_modalities' => ['text']], 'legacy' => ['modality' => 'text+image->text'], 'normalized' => ['input_modalities' => [' TEXT ', 'IMAGE', 'text'], 'output_modalities' => [' TEXT ']]] as $name => $architecture) {
    $tests['vision exact sets select text-only and text+image, not unsafe media: ' . $name] = static function () use ($architecture): void {
        $metadata = metadata(['architecture' => $architecture]);
        expectSame(true, isSelected($metadata, new ModelConfig()), 'Vision text selected');
        $image = new Message(MessageRoleEnum::user(), [new MessagePart('describe'), new MessagePart(new File('https://fixtures.invalid/image.png', 'image/png'))]);
        expectSame(true, ModelRequirements::fromPromptData(CapabilityEnum::textGeneration(), [$image], new ModelConfig())->areMetBy($metadata), 'Vision image selected');
        $transport = new FixtureTransport();
        directModel(['architecture' => $architecture], new ModelConfig(), $transport)->generateTextResult([$image]);
        expectSame('image_url', $transport->requests[0]->getData()['messages'][0]['content'][1]['type'], 'Image input encoded on text route');
        foreach (['application/pdf', 'video/mp4', 'audio/wav'] as $mime) {
            $messages = [new Message(MessageRoleEnum::user(), [new MessagePart('media'), new MessagePart(new File('https://fixtures.invalid/media', $mime))])];
            expectSame(false, ModelRequirements::fromPromptData(CapabilityEnum::textGeneration(), $messages, new ModelConfig())->areMetBy($metadata), 'Unsafe input denied');
            rejectBeforeTransport(['architecture' => $architecture], new ModelConfig(), 'Unsupported MIME type', $messages);
        }
        expectSame(false, in_array(CapabilityEnum::imageGeneration(), $metadata->getSupportedCapabilities(), true), 'No image generation advertised');
        $config = new ModelConfig();
        $config->setOutputModalities([ModalityEnum::text()]);
        expectSame(true, isSelected($metadata, $config), 'Plain text output allowed');
        $config->setOutputModalities([ModalityEnum::text(), ModalityEnum::image()]);
        expectSame(false, isSelected($metadata, $config), 'Mixed output not advertised');
        rejectBeforeTransport(['architecture' => $architecture], $config, 'non-text output modality');
    };
}
$tests['dual output metadata preserves text and adds separate image-only output'] = static function (): void {
    $extra = ['architecture' => ['modality' => 'text+image->text+image']];
    $model = metadata($extra);
    expectSame(true, isSelected($model, new ModelConfig()), 'Ordinary text on dual-output model');
    expectSame(true, in_array(CapabilityEnum::imageGeneration(), $model->getSupportedCapabilities(), true), 'Implemented image capability');
    $config = new ModelConfig();
    $config->setOutputModalities([ModalityEnum::image()]);
    expectSame(true, ModelRequirements::fromPromptData(CapabilityEnum::imageGeneration(), prompt(), $config)->areMetBy($model), 'Image-only SDK output selected');
    rejectBeforeTransport($extra, $config, 'non-text output modality');
    $config->setOutputModalities([ModalityEnum::text(), ModalityEnum::image()]);
    expectSame(false, isSelected($model, $config), 'Mixed output stays unsupported');
};
$tests['explicit supported provider requirement and schema description preserved'] = static function (): void {
    $config = schemaConfig(['name' => 'answer', 'schema' => fixture('schema'), 'description' => 'Answer envelope']);
    $config->setCustomOptions(['provider' => ['require_parameters' => true, 'only' => ['FixtureEndpoint']]]);
    $payload = requestParams(metadata(['supported_parameters' => ['structured_outputs']]), $config);
    expectSame('Answer envelope', $payload['response_format']['json_schema']['description'], 'Description retained');
    expectSame(['require_parameters' => true, 'only' => ['FixtureEndpoint']], $payload['provider'], 'Explicit true and preferences retained');
};
$tests['ordinary direct SDK options and safe custom passthrough reach transport'] = static function (): void {
    $config = new ModelConfig();
    $config->setCandidateCount(2);
    $config->setCustomOptions([
        'seed' => 42,
        'tools' => [['type' => 'function', 'function' => declaration()->toArray()]],
        'response_format' => ['type' => 'json_object'],
        'modalities' => ['text'],
        'stream' => false,
    ]);
    $transport = new FixtureTransport();
    directModel(['supported_parameters' => ['tools', 'response_format']], $config, $transport)->generateTextResult(prompt());
    $payload = $transport->requests[0]->getData();
    expectSame(2, $payload['n'], 'Inherited candidate count retained');
    expectSame(42, $payload['seed'], 'Legacy custom option retained');
    expectSame('lookup', $payload['tools'][0]['function']['name'], 'Raw function tools retained');
    expectSame(['type' => 'json_object'], $payload['response_format'], 'JSON object passthrough retained');
    expectSame(['text'], $payload['modalities'], 'Text-only modality retained');
    expectSame(false, $payload['stream'], 'Non-streaming legacy flag retained');
};
$tests['direct inline audio keeps the inherited SDK serializer without discovery advertising'] = static function (): void {
    $messages = [new Message(MessageRoleEnum::user(), [
        new MessagePart('transcribe'),
        new MessagePart(new File('data:audio/wav;base64,UklGRg==', 'audio/wav')),
    ])];
    $metadata = metadata();
    expectSame(false, ModelRequirements::fromPromptData(CapabilityEnum::textGeneration(), $messages, new ModelConfig())->areMetBy($metadata), 'Audio input is not advertised for discovery');
    $transport = new FixtureTransport();
    directModel([], new ModelConfig(), $transport)->generateTextResult($messages);
    $content = $transport->requests[0]->getData()['messages'][0]['content'];
    expectSame('input_audio', $content[1]['type'], 'Inherited inline audio serializer reached transport');
    expectSame('UklGRg==', $content[1]['input_audio']['data'], 'Audio bytes retained');
};
$tests['unsupported raw advanced contracts and unsafe output forms fail before transport'] = static function (): void {
    foreach ([
        ['tools' => [['type' => 'function', 'function' => declaration()->toArray()]]],
        ['response_format' => ['type' => 'json_object']],
        ['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'x', 'schema' => fixture('schema')]]],
        ['modalities' => ['text', 'image']],
        ['stream' => true],
    ] as $custom) {
        $config = new ModelConfig();
        $config->setCustomOptions($custom);
        rejectBeforeTransport([], $config, (string) array_key_first($custom));
    }
};
$tests['typed tools cannot be replaced by raw custom tools'] = static function (): void {
    $config = new ModelConfig();
    $config->setFunctionDeclarations([declaration()]);
    $config->setCustomOptions(['tools' => [['type' => 'function', 'function' => declaration()->toArray()]]]);
    rejectBeforeTransport(['supported_parameters' => ['tools']], $config, 'tools');
};
$tests['raw tools require supported metadata and a list of function objects'] = static function (): void {
    foreach ([
        ['lookup' => ['type' => 'function', 'function' => declaration()->toArray()]],
        'not-a-list',
        [null],
        [['type' => 'web_search', 'function' => declaration()->toArray()]],
        [['type' => 'function', 'function' => 'lookup']],
        [['type' => 'function']],
    ] as $tools) {
        $config = new ModelConfig();
        $config->setCustomOptions(['tools' => $tools]);
        rejectBeforeTransport(['supported_parameters' => ['tools']], $config, 'tools');
    }
    $config = new ModelConfig();
    $config->setCustomOptions(['tools' => [['type' => 'function', 'function' => declaration()->toArray()]]]);
    rejectBeforeTransport(['supported_parameters' => ['tool_choice']], $config, 'tools');
};
$tests['legacy metadata without JSON MIME option rejects raw JSON mode before transport'] = static function (): void {
    $original = metadata(['supported_parameters' => ['response_format']]);
    $options = array_values(array_filter($original->getSupportedOptions(), static function ($option): bool {
        return !$option->getName()->isOutputMimeType();
    }));
    $legacy = new ModelMetadata($original->getId(), $original->getName(),
        $original->getSupportedCapabilities(), $options);
    $config = new ModelConfig();
    $config->setCustomOptions(['response_format' => ['type' => 'json_object']]);
    $transport = new FixtureTransport();
    $model = new OpenRouterTextGenerationModel($legacy, OpenRouterProvider::metadata());
    $model->setConfig($config);
    $model->setHttpTransporter($transport);
    $model->setRequestAuthentication(new ApiKeyRequestAuthentication('offline-fixture-not-a-key'));
    expectThrows(static function () use ($model): void { $model->generateTextResult(prompt()); }, 'response_format');
    expectSame([], $transport->requests, 'Legacy metadata cannot silently enable JSON mode');
};
$tests['schema provider list or null rejected before transport'] = static function (): void {
    foreach ([null, ['not-an-object']] as $value) {
        $config = schemaConfig();
        $config->setCustomOptions(['provider' => $value]);
        rejectBeforeTransport(['supported_parameters' => ['structured_outputs']], $config, 'provider');
    }
};
$tests['schema lists and invalid names rejected before transport'] = static function (): void {
    foreach ([[fixture('schema')], ['name' => 'has spaces', 'schema' => fixture('schema')], ['name' => str_repeat('a', 65), 'schema' => fixture('schema')], ['name' => 'answer', 'schema' => [fixture('schema')]]] as $schema) {
        rejectBeforeTransport(['supported_parameters' => ['structured_outputs']], schemaConfig($schema), 'json_schema');
    }
};
$tests['empty object schema remains JSON object in the encoded request'] = static function (): void {
    $transport = new FixtureTransport();
    directModel(['supported_parameters' => ['structured_outputs']], schemaConfig([]), $transport)->generateTextResult(prompt());
    $json = $transport->requests[0]->getBody();
    $encoded = json_decode($json);
    expectSame(true, $encoded->response_format->json_schema->schema instanceof \stdClass, 'Empty schema encoded as object');
};
$tests['unsupported architectures excluded and explicit directional arrays take precedence'] = static function (): void {
    $directory = new MetadataDirectoryForTest();
    foreach ([['modality' => 'image->text'], ['modality' => 'audio->audio'], ['modality' => 'nonsense'],
        ['modality' => false], ['input_modalities' => 'text', 'output_modalities' => ['text']],
        ['input_modalities' => ['text'], 'output_modalities' => [false, null]], 'malformed'] as $architecture) {
        expectSame(null, $directory->parseOptionalFixture(['id' => 'fixture/unsupported', 'architecture' => $architecture]), 'Unsupported model excluded');
    }
    $model = metadata(['architecture' => ['modality' => 'text+image->image', 'input_modalities' => ['text'], 'output_modalities' => ['text']]]);
    expectSame(true, isSelected($model, new ModelConfig()), 'Explicit arrays preferred');
    $image = [new Message(MessageRoleEnum::user(), [new MessagePart('image'), new MessagePart(new File('https://fixtures.invalid/image.png', 'image/png'))])];
    expectSame(false, ModelRequirements::fromPromptData(CapabilityEnum::textGeneration(), $image, new ModelConfig())->areMetBy($model), 'Input not inferred from output/legacy');
};
$tests['malformed model discovery response fails with a controlled data error'] = static function (): void {
    $transport = new MalformedModelsTransport();
    $directory = new OpenRouterModelMetadataDirectory();
    $directory->setHttpTransporter($transport);
    $directory->setRequestAuthentication(new ApiKeyRequestAuthentication('offline-fixture-not-a-key'));
    try {
        $directory->listModelMetadata();
    } catch (ResponseException $error) {
        expectSame(true, strpos($error->getMessage(), 'data') !== false, 'Missing data named in error');
        expectSame(OpenRouterProvider::url('/models'), $transport->requests[0]->getUri(), 'Actual discovery route');
        expectSame('GET', $transport->requests[0]->getMethod()->value, 'Discovery method');
        return;
    }
    throw new RuntimeException('Malformed model discovery succeeded');
};
$tests['model discovery skips invalid identifiers and retains a valid unnamed model'] = static function (): void {
    $transport = new MixedModelsTransport();
    $directory = new OpenRouterModelMetadataDirectory();
    $directory->setHttpTransporter($transport);
    $directory->setRequestAuthentication(new ApiKeyRequestAuthentication('offline-fixture-not-a-key'));
    $models = $directory->listModelMetadata();
    expectSame(1, count($models), 'Only valid model listed');
    expectSame('fixture/discovered', $models[0]->getId(), 'Valid identifier retained');
    expectSame('fixture/discovered', $models[0]->getName(), 'Absent display name falls back to identifier');
    expectSame(1, count($transport->requests), 'Single discovery request');
};
runTests($tests);

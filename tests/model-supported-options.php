<?php

/**
 * Offline metadata and request-serialization regression tests. See tests/README.md.
 */

declare(strict_types=1);

namespace WordPress\OpenRouterAiProvider\Tests;

use ReflectionProperty;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModelMetadataDirectory;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

require __DIR__ . '/harness.php';

class CacheRevisionDirectoryForTest extends MetadataDirectoryForTest
{
    public int $fetchCount = 0;

    protected function sendListModelsRequest(): array
    {
        $this->fetchCount++;
        return ['fresh/model' => $this->parseFixture(['id' => 'fresh/model'])];
    }

    public function cacheNamespace(): string
    {
        return $this->getBaseCacheKey();
    }

    public function putCachedValue(string $key, $value): void
    {
        $this->setCache($key, $value);
    }

    public function cachedValue(string $key, $default = null)
    {
        return $this->getCache($key, $default);
    }
}

function expectOptions(ModelMetadata $metadata, array $extra = []): void
{
    $expected = array_merge([
        'systemInstruction', 'maxTokens', 'temperature', 'topP', 'stopSequences', 'customOptions',
        'inputModalities', 'outputModalities', 'outputMimeType',
    ], $extra);
    $actual = [];
    foreach ($metadata->getSupportedOptions() as $option) {
        $actual[] = $option->getName()->value;
    }
    sort($expected);
    sort($actual);
    expectSame($expected, $actual, 'Supported options (including duplicates) must match.');
}

$tests = [
    'metadata schema revision bypasses the old SDK cache key' => static function (): void {
        $directory = new CacheRevisionDirectoryForTest();
        $oldBase = 'ai_client_' . AiClient::VERSION . '_' . md5(CacheRevisionDirectoryForTest::class);
        expectSame($oldBase . '_openrouter_schema_v2', $directory->cacheNamespace(), 'Schema revision namespace');
        $property = new ReflectionProperty(AbstractApiBasedModelMetadataDirectory::class, 'localCache');
        $property->setAccessible(true);
        $property->setValue($directory, [
            $oldBase . '_models' => ['stale/model' => $directory->parseFixture(['id' => 'stale/model'])],
        ]);
        $models = $directory->listModelMetadata();
        expectSame(1, $directory->fetchCount, 'Old key cannot satisfy the new schema lookup');
        expectSame('fresh/model', $models[0]->getId(), 'Fresh model metadata returned');
        $directory->listModelMetadata();
        expectSame(1, $directory->fetchCount, 'New schema key caches the fetched map');
    },
    'cache miss honors default and malformed cached model row leaves valid model selectable' => static function (): void {
        $directory = new CacheRevisionDirectoryForTest();
        expectSame('fallback', $directory->cachedValue('models', 'fallback'), 'Cache miss default');
        $valid = unserialize(serialize($directory->parseFixture([
            'id' => 'fixture/cached', 'architecture' => ['modality' => 'text+image->text+image'],
        ])));
        $directory->putCachedValue('models', ['broken' => 'not model metadata', 'valid' => $valid]);
        $rows = $directory->cachedValue('models');
        expectSame('not model metadata', $rows['broken'], 'Malformed cache row cannot break restoration');
        expectSame(true, isSelected($rows['valid'], new ModelConfig()), 'Healthy cached row remains selectable');
    },
    'legacy cached modality sets preserve malformed entries and restore a selectable valid set' => static function (): void {
        $directory = new CacheRevisionDirectoryForTest();
        $original = $directory->parseFixture(['id' => 'fixture/legacy-cache']);
        $options = [];
        foreach ($original->getSupportedOptions() as $option) {
            $options[] = $option->getName()->isInputModalities()
                ? new SupportedOption(OptionEnum::inputModalities(), [
                    'malformed-set', [ModalityEnum::text()], ['unrecognized-modality'],
                ])
                : $option;
        }
        $legacy = new ModelMetadata($original->getId(), $original->getName(),
            $original->getSupportedCapabilities(), $options);
        $directory->putCachedValue('models', ['fixture/legacy-cache' => unserialize(serialize($legacy))]);
        $restored = $directory->cachedValue('models')['fixture/legacy-cache'];
        foreach ($restored->getSupportedOptions() as $option) {
            if ($option->getName()->isInputModalities()) {
                $values = $option->getSupportedValues();
                expectSame('malformed-set', $values[0], 'Malformed set left intact for caller to reject');
                expectSame(true, $values[1][0] === ModalityEnum::text(), 'Valid enum restored to SDK singleton');
                expectSame(['unrecognized-modality'], $values[2], 'Unknown nested value not coerced');
            }
        }
        expectSame(true, isSelected($restored, new ModelConfig()), 'Valid text set remains selectable');
    },
    'provider rejects a metadata row with no implemented generation capability' => static function (): void {
        foreach ([[], [CapabilityEnum::chatHistory()]] as $capabilities) {
            $row = new ModelMetadata('fixture/no-generation', 'No generation', $capabilities, []);
            try {
                ProviderForTest::modelForMetadata($row);
            } catch (\WordPress\AiClient\Common\Exception\RuntimeException $error) {
                expectSame(true, strpos($error->getMessage(), 'Unsupported model capabilities:') === 0,
                    'No arbitrary model is instantiated');
                continue;
            }
            throw new \RuntimeException('Expected unsupported capabilities error');
        }
    },
    'topK is rejected even when the API lists top_k' => static function (): void {
        $metadata = metadata(['supported_parameters' => ['top_k']]);
        $config = new ModelConfig();
        $config->setTopK(7);
        $selected = isSelected($metadata, $config);
        expectThrows(static function () use ($metadata, $config): void {
            requestParams($metadata, $config);
        }, 'does not support');
        $hasTopK = array_key_exists('top_k', requestParams($metadata, new ModelConfig()));
        printf(
            "  topK=7: selected=%s, request_has_top_k=%s\n",
            $selected ? 'true' : 'false',
            $hasTopK ? 'true' : 'false'
        );
        expectSame(false, $selected, 'Do not select a model for an unsupported SDK topK option.');
        expectOptions($metadata);
    },
    'other sampling mappings remain selectable and serialized' => static function (): void {
        $metadata = metadata(['supported_parameters' => [
            'top_k', 'presence_penalty', 'frequency_penalty', 'logprobs', 'top_logprobs',
        ]]);
        expectOptions($metadata, ['presencePenalty', 'frequencyPenalty', 'logprobs', 'topLogprobs']);
        $config = new ModelConfig();
        $config->setMaxTokens(64);
        $config->setTemperature(0.4);
        $config->setTopP(0.8);
        $config->setStopSequences(['END']);
        $config->setPresencePenalty(0.2);
        $config->setFrequencyPenalty(0.3);
        $config->setLogprobs(true);
        $config->setTopLogprobs(2);
        expectSame(true, isSelected($metadata, $config), 'Supported sampling config must remain selectable.');
        $params = requestParams($metadata, $config);
        foreach ([
            'max_tokens' => 64, 'temperature' => 0.4, 'top_p' => 0.8, 'stop' => ['END'],
            'presence_penalty' => 0.2, 'frequency_penalty' => 0.3, 'logprobs' => true, 'top_logprobs' => 2,
        ] as $name => $value) {
            expectSame($value, $params[$name] ?? null, "Request parameter {$name} must be preserved.");
        }
    },
    'normalized mixed parameters preserve valid mappings without duplicates or topK' => static function (): void {
        expectOptions(metadata(['supported_parameters' => [
            ' TOP_K ', 'top_k', ' PRESENCE_PENALTY ', 'presence_penalty', ' LOGPROBS ',
            ' TOOLS ', 'tools', ' STRUCTURED_OUTPUTS ', ' RESPONSE_FORMAT ',
            '', ' ', null, 17, false, [], new \stdClass(),
        ]]), ['presencePenalty', 'logprobs', 'functionDeclarations', 'outputSchema']);
    },
    'partial tools list preserves baseline options' => static function (): void {
        expectOptions(metadata(['supported_parameters' => ['tools']]), ['functionDeclarations']);
    },
    'response_format alone keeps the existing schema gate' => static function (): void {
        expectOptions(metadata(['supported_parameters' => ['response_format']]));
    },
    'structured_outputs keeps the existing JSON and schema mappings' => static function (): void {
        expectOptions(metadata(['supported_parameters' => ['structured_outputs']]), ['outputSchema']);
    },
    'batch variants are filtered out and openrouter/auto is sorted first as text-only' => static function (): void {
        $directory = new class () extends MetadataDirectoryForTest {
            /**
             * @param list<array<string, mixed>> $models
             * @return list<ModelMetadata>
             */
            public function parseList(array $models): array
            {
                return $this->parseResponseToModelMetadataList(
                    new \WordPress\AiClient\Providers\Http\DTO\Response(200, [], (string) json_encode(['data' => $models]))
                );
            }
        };

        $list = $directory->parseList([
            ['id' => 'deepseek/deepseek-v4.1-flash-1214', 'name' => 'DeepSeek'],
            ['id' => 'openai/gpt-6.3-astra:batch', 'name' => 'Astra Batch'],
            [
                'id' => 'google/gemini-2.5-flash-image',
                'name' => 'Gemini Image',
                'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text', 'image']],
            ],
            [
                'id' => 'openrouter/auto',
                'name' => 'Auto Router',
                'architecture' => ['input_modalities' => ['text', 'image'], 'output_modalities' => ['text', 'image']],
            ],
            [
                'id' => 'openrouter/auto-code',
                'name' => 'Auto Code',
                'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text', 'image']],
            ],
        ]);

        $ids = array_map(static function (ModelMetadata $m): string {
            return $m->getId();
        }, $list);
        expectSame(
            ['openrouter/auto', 'deepseek/deepseek-v4.1-flash-1214', 'google/gemini-2.5-flash-image', 'openrouter/auto-code'],
            $ids,
            ':batch should be excluded and openrouter/auto sorted first while preserving relative order.'
        );

        foreach ($list as $item) {
            $hasImage = false;
            foreach ($item->getSupportedCapabilities() as $cap) {
                if ($cap->isImageGeneration()) {
                    $hasImage = true;
                }
            }
            if ($item->getId() === 'openrouter/auto' || $item->getId() === 'openrouter/auto-code') {
                expectSame(false, $hasImage, $item->getId() . ' must not advertise imageGeneration.');
            }
            if ($item->getId() === 'google/gemini-2.5-flash-image') {
                expectSame(true, $hasImage, 'Real image models must retain imageGeneration.');
            }
        }
    },
];

foreach ([
    'missing' => [],
    'empty' => ['supported_parameters' => []],
    'null' => ['supported_parameters' => null],
    'string' => ['supported_parameters' => 'top_k,tools'],
    'integer' => ['supported_parameters' => 7],
    'object' => ['supported_parameters' => new \stdClass()],
    'invalid entries' => ['supported_parameters' => [null, false, 7, [], new \stdClass(), '', ' ']],
    'unknown names' => ['supported_parameters' => ['not_a_parameter']],
] as $name => $fixture) {
    $tests["{$name} parameters retain only baseline options"] = static function () use ($fixture): void {
        expectOptions(metadata($fixture));
    };
}

runTests($tests);

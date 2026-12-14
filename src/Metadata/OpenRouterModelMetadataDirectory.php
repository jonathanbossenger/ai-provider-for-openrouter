<?php

declare(strict_types=1);

namespace WordPress\OpenRouterAiProvider\Metadata;

use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModelMetadataDirectory;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\OpenRouterAiProvider\Provider\OpenRouterProvider;

/**
 * Class for the OpenRouter model metadata directory.
 *
 * Discovers models available from OpenRouter via the /models endpoint.
 *
 * @since 1.0.0
 *
 * @phpstan-type OpenRouterModelData array{
 *     id: string,
 *     name: string,
 *     description?: string,
 *     context_length?: int,
 *     pricing?: array{
 *         prompt?: string,
 *         completion?: string
 *     },
 *     top_provider?: array{
 *         max_completion_tokens?: int,
 *         is_moderated?: bool
 *     },
 *     architecture?: array{
 *         input_modalities?: list<string>,
 *         output_modalities?: list<string>,
 *         modality?: string,
 *         tokenizer?: string,
 *         instruct_type?: string
 *     },
 *     supported_parameters?: list<string>
 * }
 * @phpstan-type OpenRouterModelsResponseData array{
 *     data: list<OpenRouterModelData>
 * }
 */
class OpenRouterModelMetadataDirectory extends AbstractApiBasedModelMetadataDirectory
{
    /** @var list<string> Well-known MP3+voice TTS models prioritized ahead of raw catalog order. */
    private const PREFERRED_SPEECH_MODELS = [
        'elevenlabs/eleven-v4-turbo',
        'elevenlabs/eleven-v4',
        'elevenlabs/eleven-flash-v2.5',
        'elevenlabs/eleven-v3',
        'deepgram/aura-2',
    ];
    /**
     * Restore SDK enum singletons after a persistent cache unserializes models.
     * SDK 0.4.3 compares nested modality values by object identity during
     * discovery, so cloned enum objects cannot satisfy prompt requirements.
     *
     * @since 1.1.0
     *
     * @param string $key Cache key suffix.
     * @param mixed  $default Value returned for an absent key.
     * @return mixed Cached value with canonical model enum instances.
     */
    protected function getCache(string $key, $default = null)
    {
        $value = parent::getCache($key, $default);
        if ($key !== 'models' || !is_array($value)) {
            return $value;
        }
        foreach ($value as $id => $metadata) {
            if (!$metadata instanceof ModelMetadata) {
                continue;
            }
            $options = [];
            foreach ($metadata->getSupportedOptions() as $option) {
                $name = OptionEnum::from($option->getName()->value);
                $supportedValues = $option->getSupportedValues();
                if ($name->isInputModalities() || $name->isOutputModalities()) {
                    if (is_array($supportedValues)) {
                        $normalizedSets = [];
                        foreach ($supportedValues as $set) {
                            if (!is_array($set)) {
                                $normalizedSets[] = $set;
                                continue;
                            }
                            $normalizedSet = [];
                            foreach ($set as $modality) {
                                $normalizedSet[] = $modality instanceof ModalityEnum
                                    ? ModalityEnum::from($modality->value)
                                    : $modality;
                            }
                            $normalizedSets[] = $normalizedSet;
                        }
                        $supportedValues = $normalizedSets;
                    }
                } elseif ($name->isOutputFileType() && is_array($supportedValues)) {
                    $normalizedFileTypes = [];
                    foreach ($supportedValues as $fileType) {
                        $normalizedFileTypes[] = $fileType instanceof FileTypeEnum
                            ? FileTypeEnum::from($fileType->value)
                            : $fileType;
                    }
                    $supportedValues = $normalizedFileTypes;
                }
                $options[] = new SupportedOption($name, $supportedValues);
            }
            $capabilities = [];
            foreach ($metadata->getSupportedCapabilities() as $capability) {
                $capabilities[] = CapabilityEnum::from($capability->value);
            }
            $value[$id] = new ModelMetadata($metadata->getId(), $metadata->getName(), $capabilities, $options);
        }
        return $value;
    }

    /**
     * Separate this directory's current option/modality shape from previously
     * cached SDK 0.4.3 model metadata.
     *
     * @since 1.1.0
     *
     * @return string Cache namespace for this metadata schema.
     */
    protected function getBaseCacheKey(): string
    {
        return parent::getBaseCacheKey() . '_openrouter_schema_v2';
    }

    /**
     * {@inheritDoc}
     *
     * @since 1.0.0
     */
    protected function sendListModelsRequest(): array
    {
        $httpTransporter = $this->getHttpTransporter();

        $request = new Request(
            HttpMethodEnum::GET(),
            OpenRouterProvider::url($this->getModelsApiPath()),
            [],
            null
        );

        $request = $this->getRequestAuthentication()->authenticateRequest($request);

        $response = $httpTransporter->send($request);

        $modelsMetadata = $this->parseResponseToModelMetadataList($response);

        $modelMetadataMap = [];
        foreach ($modelsMetadata as $modelMetadata) {
            $modelMetadataMap[$modelMetadata->getId()] = $modelMetadata;
        }

        foreach ($this->fetchSpeechModelMetadataList() as $speechModel) {
            if (!isset($modelMetadataMap[$speechModel->getId()])) {
                $modelMetadataMap[$speechModel->getId()] = $speechModel;
            }
        }

        return $modelMetadataMap;
    }

    /**
     * Fetches and parses dedicated text-to-speech models from /audio/speech/models.
     * Failures are ignored so text and image discovery remain unaffected if the
     * speech catalog endpoint is unavailable.
     *
     * @since 1.2.0
     *
     * @return list<ModelMetadata> Ordered list of speech model metadata.
     */
    protected function fetchSpeechModelMetadataList(): array
    {
        try {
            $httpTransporter = $this->getHttpTransporter();
            $request = new Request(
                HttpMethodEnum::GET(),
                OpenRouterProvider::url($this->getSpeechModelsApiPath()),
                [],
                null
            );
            $request = $this->getRequestAuthentication()->authenticateRequest($request);
            $response = $httpTransporter->send($request);
            if (!$response->isSuccessful()) {
                return [];
            }
            return $this->parseSpeechResponseToModelMetadataList($response);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Parses the OpenRouter /audio/speech/models API response into ModelMetadata entries.
     * Models with both MP3 support and a published voice enum are ordered ahead of
     * unknown-voice or non-MP3 models so zero-config TTS works out of the box.
     *
     * @since 1.2.0
     *
     * @param Response $response HTTP response from /audio/speech/models.
     * @return list<ModelMetadata> List of speech model metadata.
     */
    protected function parseSpeechResponseToModelMetadataList(Response $response): array
    {
        $responseData = $response->getData();
        if (!is_array($responseData) || !isset($responseData['data']) || !is_array($responseData['data'])) {
            return [];
        }

        $curated = [];
        $preferred = [];
        $fallback = [];
        foreach ($responseData['data'] as $model) {
            if (!is_array($model)) {
                continue;
            }
            $parsed = $this->parseSpeechModelToMetadata($model);
            if ($parsed === null) {
                continue;
            }
            $curatedIndex = array_search($parsed['metadata']->getId(), self::PREFERRED_SPEECH_MODELS, true);
            if ($curatedIndex !== false) {
                $curated[(int) $curatedIndex] = $parsed['metadata'];
            } elseif ($parsed['hasPreferredDefaults']) {
                $preferred[] = $parsed['metadata'];
            } else {
                $fallback[] = $parsed['metadata'];
            }
        }
        ksort($curated);

        return array_merge(array_values($curated), $preferred, $fallback);
    }

    /**
     * Parses a single entry from /audio/speech/models into ModelMetadata.
     *
     * @since 1.2.0
     *
     * @param array<string, mixed> $model Raw speech model entry.
     * @return array{metadata: ModelMetadata, hasPreferredDefaults: bool}|null
     */
    protected function parseSpeechModelToMetadata(array $model): ?array
    {
        if (!isset($model['id']) || !is_string($model['id']) || $model['id'] === '') {
            return null;
        }
        $modelId = $model['id'];
        $modelName = isset($model['name']) && is_string($model['name']) ? $model['name'] : $modelId;

        $speechParams = [];
        $outputModalities = $model['output_modalities'] ?? [];
        if (is_array($outputModalities)) {
            foreach ($outputModalities as $entry) {
                if (is_array($entry) && ($entry['type'] ?? null) === 'speech') {
                    $params = $entry['supported_parameters'] ?? [];
                    if (is_array($params)) {
                        $speechParams = $params;
                    }
                    break;
                }
            }
        }

        $formatMap = [
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'pcm' => 'audio/pcm',
        ];
        $mimeTypes = [];
        $formatDescriptor = $speechParams['response_format'] ?? null;
        if (is_array($formatDescriptor) && ($formatDescriptor['type'] ?? null) === 'enum') {
            foreach ($this->normalizeStrings($formatDescriptor['values'] ?? []) as $fmt) {
                if (isset($formatMap[$fmt])) {
                    $mimeTypes[] = $formatMap[$fmt];
                }
            }
        }
        if ($mimeTypes === []) {
            $mimeTypes = ['audio/mpeg'];
        } else {
            $mimeTypes = array_values(array_unique($mimeTypes));
        }

        $voices = null;
        $voiceDescriptor = $speechParams['voice'] ?? null;
        if (
            is_array($voiceDescriptor)
            && ($voiceDescriptor['type'] ?? null) === 'enum'
            && is_array($voiceDescriptor['values'] ?? null)
        ) {
            $cleanVoices = [];
            foreach ($voiceDescriptor['values'] as $voice) {
                if (is_string($voice) && trim($voice) !== '') {
                    $cleanVoices[] = trim($voice);
                }
            }
            $cleanVoices = array_values(array_unique($cleanVoices));
            if ($cleanVoices !== []) {
                $voices = $cleanVoices;
            }
        }

        $options = [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::audio()]]),
            new SupportedOption(OptionEnum::outputFileType(), [FileTypeEnum::inline()]),
            new SupportedOption(OptionEnum::outputMimeType(), $mimeTypes),
            new SupportedOption(OptionEnum::outputSpeechVoice(), $voices),
            new SupportedOption(OptionEnum::customOptions()),
        ];

        return [
            'metadata' => new ModelMetadata(
                $modelId,
                $modelName,
                [CapabilityEnum::textToSpeechConversion()],
                $options
            ),
            'hasPreferredDefaults' => $voices !== null && in_array('audio/mpeg', $mimeTypes, true),
        ];
    }

    /**
     * Gets the API path for listing dedicated text-to-speech models.
     *
     * @since 1.2.0
     *
     * @return string API path.
     */
    protected function getSpeechModelsApiPath(): string
    {
        return '/audio/speech/models';
    }

    /**
     * Parses the OpenRouter API response to a list of model metadata.
     *
     * @since 1.0.0
     *
     * @param Response $response HTTP response from OpenRouter.
     * @return ModelMetadata[] List of model metadata.
     * @throws ResponseException If response is invalid.
     */
    protected function parseResponseToModelMetadataList(Response $response): array
    {
        /** @var OpenRouterModelsResponseData $responseData */
        $responseData = $response->getData();

        if (!isset($responseData['data']) || !is_array($responseData['data'])) {
            throw ResponseException::fromMissingData('OpenRouter', 'data');
        }

        $modelsMetadata = [];
        foreach ($responseData['data'] as $model) {
            $modelMetadata = $this->parseModelToMetadata($model);
            if (null !== $modelMetadata) {
                $modelsMetadata[] = $modelMetadata;
            }
        }

        return $modelsMetadata;
    }

    /**
     * Parses a single model from the OpenRouter API response to ModelMetadata.
     *
     * @since 1.0.0
     *
     * @param array<string, mixed> $model Model data from OpenRouter API.
     * @return ModelMetadata|null Model metadata or null if model should be skipped.
     */
    protected function parseModelToMetadata(array $model): ?ModelMetadata
    {
        if (!isset($model['id']) || !is_string($model['id']) || $model['id'] === '') {
            return null;
        }

        $modelId = $model['id'];
        $modelName = isset($model['name']) && is_string($model['name']) ? $model['name'] : $modelId;

        $modalities = $this->getModalities($model);
        $capabilities = $this->determineCapabilities($modalities);
        if ($capabilities === []) {
            return null;
        }
        $options = $this->determineSupportedOptions($model, $modalities);

        return new ModelMetadata(
            $modelId,
            $modelName,
            $capabilities,
            $options
        );
    }

    /**
     * One normalized input/output interpretation, preferring explicit arrays.
     * Missing legacy architecture retains the text baseline; malformed explicit
     * metadata adds no modality. Text and image routes use these same values.
     *
     * @since 1.1.0
     *
     * @param array<string, mixed> $model Model data.
     * @return array{input: list<string>, output: list<string>}
     */
    protected function getModalities(array $model): array
    {
        $architecture = $model['architecture'] ?? [];
        if (!is_array($architecture)) {
            return ['input' => [], 'output' => []];
        }
        $legacy = $architecture['modality'] ?? 'text->text';
        $parts = is_string($legacy) ? explode('->', $legacy) : [];
        /** @var array{input: list<string>, output: list<string>} $modalities */
        $modalities = ['input' => [], 'output' => []];
        foreach (['input', 'output'] as $index => $direction) {
            $key = $direction . '_modalities';
            $values = array_key_exists($key, $architecture)
                ? $architecture[$key]
                : (count($parts) === 2 ? explode('+', $parts[$index]) : []);
            $modalities[$direction] = $this->normalizeStrings($values);
        }
        return $modalities;
    }

    /**
     * Advertise only implemented routes with a text-bearing prompt.
     *
     * @since 1.1.0
     *
     * @param array{input: list<string>, output: list<string>} $modalities Modalities.
     * @return list<CapabilityEnum> Supported capabilities.
     */
    protected function determineCapabilities(array $modalities): array
    {
        if (!in_array('text', $modalities['input'], true)) {
            return [];
        }
        $capabilities = [];
        if (in_array('text', $modalities['output'], true)) {
            $capabilities = [CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory()];
        }
        if (in_array('image', $modalities['output'], true)) {
            $capabilities[] = CapabilityEnum::imageGeneration();
            if ($capabilities === [CapabilityEnum::imageGeneration()]) {
                $capabilities[] = CapabilityEnum::chatHistory();
            }
        }
        return $capabilities;
    }

    /**
     * Serialized options and exact modality sets for text and image routes.
     *
     * @since 1.1.0
     *
     * @param array<string, mixed> $model Model data.
     * @param array{input: list<string>, output: list<string>} $modalities Modalities.
     * @return list<SupportedOption> Supported options.
     */
    protected function determineSupportedOptions(array $model, array $modalities): array
    {
        // These six options were always advertised by the 1.0.0 directory,
        // including when supported_parameters was partial or missing. Keep
        // their discovery behavior for existing PromptBuilder integrations.
        $supportedOptions = [
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(OptionEnum::temperature()),
            new SupportedOption(OptionEnum::topP()),
            new SupportedOption(OptionEnum::stopSequences()),
            new SupportedOption(OptionEnum::customOptions()),
        ];
        $supportedParameters = $this->getSupportedParameters($model);
        $parameterOptions = [
            'presence_penalty' => OptionEnum::presencePenalty(),
            'frequency_penalty' => OptionEnum::frequencyPenalty(),
            'logprobs' => OptionEnum::logprobs(),
            'top_logprobs' => OptionEnum::topLogprobs(),
            'tools' => OptionEnum::functionDeclarations(),
        ];
        foreach ($parameterOptions as $parameter => $option) {
            if (in_array($parameter, $supportedParameters, true)) {
                $supportedOptions[] = new SupportedOption($option);
            }
        }
        $schema = in_array('structured_outputs', $supportedParameters, true);
        if ($schema) {
            $supportedOptions[] = new SupportedOption(OptionEnum::outputSchema());
        }
        $mimeTypes = ['text/plain'];
        if ($schema || in_array('response_format', $supportedParameters, true)) {
            $mimeTypes[] = 'application/json';
        }
        $supportedOptions[] = new SupportedOption(OptionEnum::outputMimeType(), $mimeTypes);

        if (!in_array('text', $modalities['output'], true)) {
            // Image-only models must not inherit text options they cannot serialize.
            $supportedOptions = [
                new SupportedOption(OptionEnum::systemInstruction()),
                new SupportedOption(OptionEnum::customOptions()),
            ];
        }

        // SDK matches exact sets. Advertise only the implemented prompt forms.
        $inputSets = [[ModalityEnum::text()]];
        if (in_array('image', $modalities['input'], true)) {
            $inputSets[] = [ModalityEnum::text(), ModalityEnum::image()];
        }
        $supportedOptions[] = new SupportedOption(OptionEnum::inputModalities(), $inputSets);
        $outputSets = [];
        if (in_array('text', $modalities['output'], true)) {
            $outputSets[] = [ModalityEnum::text()];
        }
        if (in_array('image', $modalities['output'], true)) {
            $outputSets[] = [ModalityEnum::image()];
        }
        $supportedOptions[] = new SupportedOption(OptionEnum::outputModalities(), $outputSets);
        return $supportedOptions;
    }

    /**
     * Returns normalized API parameters supported by the OpenRouter model.
     *
     * @since 1.0.0
     *
     * @param array<string, mixed> $model Model data from OpenRouter API.
     * @return list<string> List of supported parameter names.
     */
    private function getSupportedParameters(array $model): array
    {
        return $this->normalizeStrings($model['supported_parameters'] ?? []);
    }

    /**
     * @since 1.1.0
     *
     * @param mixed $values Untrusted API metadata.
     * @return list<string> Normalized, nonempty, distinct string values.
     */
    private function normalizeStrings($values): array
    {
        if (!is_array($values)) {
            return [];
        }
        $normalized = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                continue;
            }
            $value = strtolower(trim($value, " \n\r\t\v\0"));
            if ($value !== '') {
                $normalized[] = $value;
            }
        }
        return array_values(array_unique($normalized));
    }

    /**
     * Gets the API path for listing models.
     *
     * @since 1.0.0
     *
     * @return string API path.
     */
    protected function getModelsApiPath(): string
    {
        return '/models';
    }
}

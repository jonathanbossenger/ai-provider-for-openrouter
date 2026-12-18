# Offline text and image provider regression tests

Prerequisites: PHP >= 7.4 with JSON, Composer and network only for dependency installation.
No WordPress bootstrap, HTTP adapter, credentials or inference calls are needed. All transports are fixtures.

The root development lock is inconsistent on trunk (lint tools absent); do not update it for this slice.
Prepare a NEW isolated directory, copy the existing lock and install its exact packages including
wordpress/php-ai-client 0.4.3 at b47c878b161af543f947fdb62999ecc8604998d3:

```sh
# TMPDIR can be set to your approved scratch location; no host-specific paths are required.
deps="${TMPDIR:?Set TMPDIR to an approved scratch directory}/openrouter-test-deps-$(php -r 'print bin2hex(random_bytes(8));')"
php tests/bootstrap-dependencies.php "$deps"
composer --working-dir="$deps" install --no-interaction --no-progress --no-plugins --no-scripts
php tests/run.php "$deps/vendor/autoload.php"
```

Composer warns that the copied lock hash differs from the reduced manifest; the locked versions
are deliberately retained. No dependency update is performed. The bootstrap refuses an existing
directory, runs no external commands, and never deletes anything. Keep the printed path for replay.

The supported-options runner (19 cases) evolves PR #3 head
1386a995a8892dcf688e7047601d87ced9808562, authored by @foo-bender. Parameter intent originated with @bradvin at 0e0d2797e9281260aa2a3fc7acc88e1c368dfd09;
baseline fix at 6caee1b3e05a013197809ae5468cb5c719f0e1a8 and topK fix at the
head above. Only those tests and specific option/helper additions are reused,
not competing whole metadata files or older configs/docs.

## Text contract gate

The text-contract suite exercises the real SDK PromptBuilder, registry/model-requirements
selection and mocked /models + /chat/completions request creation. Models and response files
under fixtures/ are deliberately synthetic offline examples, not recorded production data.
The combined gate includes system instructions, function declarations and JSON schemas through
asJsonResponse (the PHP builder equivalent of WordPress as_json_response), asOutputSchema,
and direct usingModelConfig. Pinned ModelConfig itself defaults schema MIME to JSON; an
additional config fixture overrides the getter to prove genuinely unset MIME is handled.

Runtime policy:
- Keep additive text baseline, including plain text MIME, even without advanced metadata.
- Only tools evidence enables declarations. response_format OR structured_outputs enables
  JSON mode; structured_outputs specifically enables schemas. Typed topK is not encoded.
- Raw JSON schemas are wrapped as name=response/schema without forcing strict mode. SDK
  envelopes retain their name, description and explicit strict=true or strict=false. Incompatible explicit
  MIME, malformed envelopes, contradictory provider.require_parameters and custom contract
  collisions fail locally. Schema requests preserve provider preferences and enforce
  require_parameters=true. No schema-dropping retries. Ordinary text calls on dual models
  remain on the text serializer/parser and do not request image modalities.
- Exact implemented input sets are [text] and, for vision, [text,image]. Text output is [text].
  Architecture input/output arrays take precedence over legacy modality; each direction is
  normalized separately. Image-capable models additionally advertise separate [image]
  output for the implemented image route, never mixed [text,image]. PDF, video, audio
  and streaming are not advertised. Directly supplied text models retain the parent
  SDK's candidate-count and supported file serialization; advanced tools/schema/JSON
  guards still apply. Custom text-only modalities and stream=false are accepted,
  while image-output modalities and active streaming are rejected before transport.
  Historical baseline sampling options remain for backward compatibility.

PR #8 head faf076cedaf737d974395eeeadb5dff0b3484382 (Copilot,
verified commit identity @copilot-swe-agent[bot])
provides the text-only multimodal intent. PR #9 head
adcb8014ee91578a29962b5f89009f1a5cee3a95 by @epeicher provides tool/structured-output discovery intent.
Their whole metadata implementations are not copied; the integration uses one normalized
owner, separates tools/JSON/schema evidence, and advertises only implemented media forms.
PR #7 image intent is implemented in the separate image slice described below.
Issue #11 and subsequent maintainer review on PR #12 record the capability policy.
These fixtures are offline contracts; authenticated acceptance is recorded separately
on PR #12 and applies only to the tested revision.

The tests execute the provider parser, real SDK requirement selection and inherited serializer.
They prove no typed topK is selectable when the SDK omits top_k, preserving other option mappings.

## Image contract gate

The runner also executes 171 image contracts (244 provider contracts: 19 options, 54 text,
171 image; plus 3 plugin bootstrap and 8 live-guard contracts, 255 default tests total). Real SDK registry/PromptBuilder `generateImageResult()` performs normal
image-only requirement selection and interface dispatch. Synthetic dual-output,
image-only, text-only and malformed metadata fixtures and a strict mock transport
exercise requests and results. No generated/input URL or local path is retrieved.

- Image generation and editing use POST `/chat/completions`, not `/images` or
  `/images/generations`. Only image calls set wire `modalities`: `["text","image"]`
  for dual models and `["image"]` for image-only models. These are distinct from
  the SDK's exact `[image]` output requirement. The dedicated Image API's options
  and discovery are not implemented.
- Text plus optional reference images and complete message history/system are
  preserved. Image inputs accept HTTP(S) URLs without credentials/fragments or
  canonical base64 data URIs declaring PNG, JPEG, WebP or GIF. URLs are forwarded
  to OpenRouter, never downloaded by this adapter. Caller-created SDK File DTOs
  may themselves read caller-supplied local files; this adapter adds no path or
  URL resolution from generated responses.
- Image calls accept systemInstruction, image-only outputModalities, inline
  outputFileType (`remote` is rejected locally), and bounded
  customOptions (`image_config` with a validated aspect ratio; `user`; provider `only/order/ignore`, `allow_fallbacks`, simple
  `sort`). Every other configured SDK field is rejected locally, even explicit
  candidateCount=1: count, MIME type, size/aspect/orientation, sampling,
  tools/schema and streaming are not silently ignored or coerced. Custom options
  cannot override model/messages/modalities or bypass those restrictions. Shared
  dual-model metadata still supports text tools/schema/options; this is not a
  claim that those options work on image calls.
- Results parse `choices[].message.images[].image_url.url` and retain candidate/
  image order, optional response text, result ID and response model in additional
  data. Supported declared result MIME is PNG/JPEG/WebP/GIF (MIME casing is
  normalized). Canonical nonempty base64 is validated before SDK File construction;
  these are MIME declarations, not a guarantee of decoded raster validity.
  Remote result URLs are rejected because their MIME is unknown, never guessed
  from a `.png` extension or fetched. Empty, malformed or unsupported responses
  and streaming fail with controlled errors rather than successful empty results.
- Usage maps prompt_tokens to prompt/input, completion_tokens to completion/output,
  and total_tokens to total. SDK 0.4.3 requires integers and has no nullable count:
  absent/null counts use a zero compatibility placeholder, never an inferred total.
  Consumers must use the unknown-name list to distinguish missing counts from measured zero.
  A placeholder is not proof of zero cost and must not be used to infer billing.
  Original optional/nested usage is retained in additionalData.openrouter_usage;
  additionalData.openrouter_unknown_token_counts names unknown fields. This is
  not a universal SDK unknown-count convention or proven billing compatibility.

PR #7 provenance: head 826b0c8c94a10e771ea1592fc4f379ab7fe948f1; authored by
@copilot-swe-agent[bot], with verified
trailers crediting @jonathanbossenger
in commits 3df7074ee2bacc5ff323363465bfc9b5aab21c74,
293c4eabcab8ba487b9e44c13c0b5b0b860ad822 and the head above. Its routing/editing
intent is retained; endpoint, exact modality sets, MIME/usage and parser naming
are reworked against the pinned SDK and current OpenRouter Chat Completions docs:
https://openrouter.ai/docs/api/api-reference/chat/create-a-chat-completion
and https://openrouter.ai/docs/guides/overview/multimodal/image-understanding.
The separate current Image API is documented at
https://openrouter.ai/docs/guides/overview/multimodal/image-generation.

Tests/bootstrap are development-only: /tests is excluded by .distignore from the
WordPress release filter and by .gitattributes export-ignore from source/Composer
archives. Run these commands from a Git checkout, not a release/source archive.
The suite also runs on actual PHP 7.4.30. Current authenticated WordPress and
image/editing evidence is recorded on PR #12 for the exact tested revision. These
fixtures do not prove live inference or actual OpenStation application integration.

## Image response tolerance

Optional `tool_calls`, `function_call`, `audio`, and `video` fields may be absent,
null, or exactly [] (no payload). Other values are rejected. Missing/null
`finish_reason` maps to stop after valid image parsing; explicit error or unsupported
reasons still fail. SVG results are rejected before File construction. Declared
raster MIME/base64 validation does not replace pixel decoding in a consumer.

Metadata uses a parser-revision cache suffix so an update does not reuse records
from the previous capability parser. Serialized enum values are compared by their
predicates/values, rather than relying on singleton object identity.

## WordPress integration tests

The portable integration runners live under `tests/integration/`. Run them against
an explicitly disposable WordPress installation with this checkout activated as
the OpenRouter provider. The runner verifies the provider's loaded source path so
it cannot silently test a different installed copy. Keep dependency installs,
logs, coverage data, generated images and credential files outside the checkout.

The offline WordPress matrix uses synthetic HTTP responses and requires no API
key. Run both ordinary and serialize/unserialize cache modes; these exercise real
plugin registration, Core's `wp_ai_client_prompt()` builders, selection, transport
adapter and result parsing. They include text and image generation, reference
input/history/system preservation, tools and tool-result round trips, JSON/schema,
strict flags, rejected options/media, image-only fixtures and usage placeholders.

```sh
php tests/integration/offline.php --wordpress "$DISPOSABLE_WP" --cache normal
php tests/integration/offline.php --wordpress "$DISPOSABLE_WP" --cache serialized
```

These integration fixtures are not recorded provider responses. They prove local
contracts; only an explicitly authorized live run can establish actual inference.

## Optional coverage measurement

Xdebug coverage is optional and does not change the dependency pin. Use a PHP
runtime and matching Xdebug library built for that runtime. Coverage artifacts
must go to a new external directory. Ordinary test runs do not require Xdebug.

```sh
"$COVERAGE_PHP" -d xdebug.mode=coverage -d zend_extension="$XDEBUG_LIBRARY" \
    tests/coverage.php "$DEPS/vendor/autoload.php" "$COVERAGE_OUTPUT" "$XDEBUG_LIBRARY"
```

Coverage reports identify first-party executable lines and Xdebug branch blocks.
A branch-block percentage is not proof of every possible execution path or every
behavior of the SDK, WordPress, models, or downstream consumers. Keep uncovered
paths and the tested runtime versions visible in acceptance evidence.

## Opt-in live text and image acceptance

Inspect the exact live matrix without loading WordPress or a key:

```sh
php tests/integration/live.php --list
php tests/integration/live.php --self-test
php tests/integration/guard-contracts.php
```

The matrix contains 17 named cases and at most 18 generation requests (the tool
round trip uses two). Combined schema cases serialize the function declarations
but set `tool_choice: none` to require a final JSON answer; the separate tool-cycle
case validates an actual function call and its response turn. Plain text checks
validate nonempty UTF-8 and exact raw-to-parsed content preservation rather than
model-specific greeting capitalization or punctuation. It covers plain text, system/history, sampling, JSON,
explicit strict schema, optional-field schema with explicit false, combined
system/tools/schema, vision input, deterministic tool execution and response,
ordinary text on a dual-capability model, image generation, reference editing,
landscape/portrait aspect ratio, and text/image selection from serialized caches.
Models are pinned to `openai/gpt-4.1-mini` and `google/gemini-2.5-flash-image`.
Catalog availability/support and successful inference remain different evidence.

Before spending anything, replay every live builder against synthetic WordPress
HTTP responses. This validates outgoing payloads and assertions with no key or
outbound inference:

```sh
php tests/integration/dry-run.php --wordpress "$DISPOSABLE_WP"
```

For an authorized live run, create a private credential file outside the checkout
(mode 0600, containing only the test key). Use a new existing external directory
for the ledger, sanitized JSON records and generated PNGs:

```sh
php tests/integration/live.php \
    --wordpress "$DISPOSABLE_WP" --key-file "$TEST_KEY_FILE" \
    --evidence "$LIVE_EVIDENCE" --max-requests 20 --budget-usd 3 \
    --allow-paid --case all
```

Without `--allow-paid` and explicit limits the runner refuses to start. The ledger
persists a reservation before each generation request, locks against concurrent
runs, rejects corrupt state and model/endpoint changes, and prevents attempted
cases from being retried. Actual reported costs replace reservations; absent
costs retain their conservative reservation and remain labelled unknown. The
hard local policy limits are 20 requests and US$3; those controls are monitored
request guards, not a claim of a provider-enforced per-run spending cap. Text
outputs are bounded at 128 tokens, including text on the dual-capability model.
Unsupported image output limits are not silently sent or invented. Prefer an
OpenRouter test key with its own credit limit as an additional account control.

Use `--case NAME` for a separately authorized distinct case. Reusing the same
ledger preserves its original caps and skips attempted cases; deleting a ledger
does not authorize more spending. There are no automatic retries, schema
rewrites, JSON-mode downgrades, arbitrary tool actions or generated URL downloads.
The only executable tool is a deterministic echo with validated arguments.

Live schema outputs are validated against the complete small requested schemas.
Generated rasters are fully decoded with GD and checked for declared MIME,
dimensions, nonempty bytes, raw-result identity/order and usage mapping. Saved
PNG previews may be re-encoded; the recorded SHA-256 identifies original response
bytes. The runner requires GD. It omits credentials, headers, private prompts,
account IDs and image base64 from evidence. Raw upstream errors are allowlisted
and sanitized.

## Coverage map and limits

| Gate | Cases and purpose |
|---|---|
| `model-supported-options.php` | 19 metadata, cache, discovery, dispatch and option contracts |
| `text-contracts.php` | 54 text, tools/round trip, JSON/schema, true/false/unset strict, vision and rejection contracts |
| `image-contracts.php` | 171 image selection, input/history/configuration, result/MIME/order/usage/finish and malformed-response contracts |
| `plugin-no-wordpress.php`, `plugin-bootstrap.php` | 3 absent-WordPress, absent/late-SDK and repeated-registration contracts |
| `integration/guard-contracts.php` | 8 keyless opt-in/model/endpoint/count/cost/ledger/locking guards; included in the default runner |
| `integration/offline.php` | 37 WordPress cases per cache mode (normal and serialize/unserialize), including connector logo |
| `integration/dry-run.php` | All 17 live case builders and assertions with synthetic transport; zero inference |
| `integration/live.php` | Explicitly authorized authenticated text and image matrix, separate from fixtures |

As measured on PHP 7.4.30/Xdebug 3.1.0, the default tests exercise 470/474
first-party executable lines, 547/552 Xdebug branch blocks, and 665/790 recorded
control-flow edges. Plugin entrypoint, autoloader, provider, metadata and text
executable lines are all covered. Four remaining image lines defend malformed
cached set shapes or File/requirements states normally rejected by the SDK
before reaching them; they are reported as uncovered rather than hidden.

No finite matrix proves every combination or model/provider behavior. Live
image-only models, arbitrary remote result URLs, absent usage and malformed
provider responses may be unavailable to trigger live; applicable cases remain
explicitly synthetic tests. The dedicated Image API, streaming, SVG rendering,
actual OpenStation application behavior and downstream billing consumers are
outside this implemented test matrix. Source-scoped lint/static passes do not
resolve the known root Composer/default PHPCS configuration debt or establish
that deployment/GitHub-mutating workflows ran successfully.

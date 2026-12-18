=== AI Provider for OpenRouter ===
Contributors: psykro, bradvin, epeicher, webdevmattcrom
Tags: ai, openrouter, artificial-intelligence, connector
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 1.1.0
Requires PHP: 7.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI Provider for OpenRouter for the PHP AI Client SDK.

== Description ==

This plugin provides OpenRouter integration for the PHP AI Client SDK. It enables WordPress sites to use hundreds of AI models from various providers through OpenRouter's unified, OpenAI-compatible API.

== External services ==

This plugin connects to the [Open Router API](https://openrouter.ai/docs/) to generate text and images using compatible AI models.

Using this plugin requires an OpenRouter API key, which can be obtained by creating an account on the [OpenRouter](https://openrouter.ai/) website. Create an account and generate an API key at https://openrouter.ai/settings/keys.

You can find the OpenRouter terms of service here: https://openrouter.ai/terms, and their privacy policy here: https://openrouter.ai/privacy.

**Features:**

* Text generation with compatible OpenRouter models
* Image generation and editing with compatible image-output models via Chat Completions
* Text and optional reference-image prompts; unsupported image options are rejected
* Automatic model discovery from the OpenRouter API
* Automatic provider registration

Available models are dynamically discovered from the OpenRouter /models endpoint, including models from OpenAI, Anthropic, Google, Meta, Mistral, and many more.

**Requirements:**

* PHP 7.4 or higher
* For WordPress 6.9, the [wordpress/php-ai-client](https://github.com/WordPress/php-ai-client) package must be installed
* For WordPress 7.0 and above, no additional changes are required
* OpenRouter API key

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/ai-provider-for-openrouter/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Configure your OpenRouter API key via the `OPENROUTER_API_KEY` environment variable or constant

== Frequently Asked Questions ==

= How do I get an OpenRouter API key? =

Visit [OpenRouter](https://openrouter.ai/) to create an account and generate an API key at https://openrouter.ai/settings/keys.

= Does this plugin work without the PHP AI Client? =

No, this plugin requires the PHP AI Client plugin to be installed and activated. It provides the OpenRouter-specific implementation that the PHP AI Client uses.

= Where can I find the source code for this plugin? =

The source code for this plugin is available on GitHub at https://github.com/jonathanbossenger/ai-provider-for-openrouter. You can also report issues and contribute to the plugin there.

== Changelog ==

= 1.1.0 =

* Added image generation and editing with compatible image-output models via Chat Completions
* Added support for reference-image prompts; unsupported image options are rejected before the request is sent
* Added tool calling (function declarations) for compatible text models
* Added structured JSON output via JSON schema for compatible text models
* Added image input support for compatible multimodal text models
* Improved model metadata so each model only advertises the options and modalities it supports
* Added an External services section and source code FAQ to the readme

= 1.0.0 =

* Initial release
* Support for text generation models via OpenRouter
* Automatic model discovery from the OpenRouter API

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider
    |--------------------------------------------------------------------------
    |
    | Only Anthropic is configured: supplier catalog enrichment in Admin →
    | Imports is the one AI feature (see config/enrichment.php). Credentials
    | live in `.env` only, never in the database or the repository.
    |
    */

    'default' => 'anthropic',

    'caching' => [
        'embeddings' => [
            'cache' => false,
            'store' => env('CACHE_STORE', 'database'),
            'individually' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers
    |--------------------------------------------------------------------------
    |
    | The SDK posts to `{url}/messages`, so `url` must end in `/v1`. It is
    | added when ANTHROPIC_URL leaves it off, as Claude Code's
    | ANTHROPIC_BASE_URL does: on a proxy the bare `/messages` path is often
    | its web page, not the API. The key is sent as the `x-api-key` header,
    | the same one the Anthropic API and Anthropic-compatible proxies accept.
    |
    | An Anthropic-compatible proxy may refuse request features the first-party
    | API has, so two are switchable:
    |
    | - `anthropic_beta`: the SDK sends a web-fetch beta header by default,
    |   which enrichment never needs. Empty sends no beta header at all.
    | - `use_native_structured_output`: true sends the JSON schema as
    |   `output_config.format`. False asks for it through a forced tool call
    |   instead, for a proxy or model that ignores `output_config` (on some
    |   proxies Sonnet and Opus answer in free text). The first-party API
    |   rejects forced tool calls for Claude Sonnet 5.5 and Opus 5.5, so there
    |   keep this on.
    |
    */

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => preg_replace('#(?:/v1)?/*$#', '/v1', (string) env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'), 1),
            'anthropic_beta' => env('ANTHROPIC_BETA', ''),
            'use_native_structured_output' => (bool) env('ANTHROPIC_NATIVE_STRUCTURED_OUTPUT', true),
        ],
    ],

];

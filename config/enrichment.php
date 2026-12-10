<?php

return [

    /*
    |--------------------------------------------------------------------------
    | AI enrichment of supplier catalog exports (Admin → Imports)
    |--------------------------------------------------------------------------
    |
    | The server-side version of the `enrich-supplier-export` skill: it turns
    | an exported catalog into an upload-ready file with the provider in
    | config/ai.php. The manual round trip (download, enrich locally, check,
    | upload) never depends on any of this, so it is the fallback whenever AI
    | is off, unconfigured or failing.
    |
    | `enabled` is the kill switch. Without an API key the panel offers only
    | the manual steps, whatever this says.
    |
    */

    'enabled' => (bool) env('AI_ENRICHMENT_ENABLED', true),

    'provider' => env('AI_ENRICHMENT_PROVIDER', 'anthropic'),

    /*
    | Claude Haiku 5.5 is the default: structured catalog copy against a fixed
    | schema and rule set, at a fraction of a larger model's price, and it
    | accepts both ways of asking for structured output (see config/ai.php).
    | Every answer is checked against the upload rules before anyone sees it.
    | For harder catalogs, set AI_ENRICHMENT_MODEL=claude-sonnet-5-5 (keep
    | native structured output on with it).
    */

    'model' => env('AI_ENRICHMENT_MODEL', 'claude-haiku-5-5'),

    /*
    | Shared hosting: each request to the model is kept small and short, so
    | one slow answer cannot outlast the HTTP timeout and a failure costs one
    | chunk, not the whole catalog. The run itself is a background CLI process
    | started by the scheduler, so no web request time limit applies to it.
    |
    | items_per_request : items sent to the model in one request.
    | timeout_seconds   : HTTP timeout for one request.
    | max_tokens        : the most the model may write for one request.
    | attempts          : tries per request before the run fails.
    | max_items         : a larger export is refused; enrich it locally.
    */

    'items_per_request' => (int) env('AI_ENRICHMENT_ITEMS_PER_REQUEST', 6),
    'timeout_seconds' => (int) env('AI_ENRICHMENT_TIMEOUT_SECONDS', 180),
    'max_tokens' => (int) env('AI_ENRICHMENT_MAX_TOKENS', 32000),
    'attempts' => 2,
    'max_items' => 600,

    /*
    | Runs start on their own after every export and every scan that leaves
    | new items waiting. Items whose automatic run failed are tried again
    | only after this many hours, so a broken provider is not paid for on
    | every scan. The "Review waiting batches" button ignores this.
    */

    'retry_failed_after_hours' => (int) env('AI_ENRICHMENT_RETRY_FAILED_AFTER_HOURS', 6),

    /*
    |--------------------------------------------------------------------------
    | Product aliases
    |--------------------------------------------------------------------------
    |
    | Other names suppliers and writers use for one catalog product, mapped to
    | its canonical title. Review consolidation (CatalogConsolidator) files an
    | item proposed under an alias on the canonical product, so one service
    | never splits into two products. Matching ignores case and punctuation.
    |
    */

    'product_aliases' => [
        'Gemini' => 'Google AI',
        'Google Gemini' => 'Google AI',
        'Gemini AI' => 'Google AI',
        'Open AI ChatGPT' => 'ChatGPT',
        'Chat GPT' => 'ChatGPT',
        'Spotify Premium' => 'Spotify',
        'CapCut Pro' => 'CapCut',
        'YouTube' => 'YouTube Premium',
        'Microsoft Office' => 'Microsoft 365',
        'Office 365' => 'Microsoft 365',
    ],

];

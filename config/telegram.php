<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin bot
    |--------------------------------------------------------------------------
    |
    | The private bot the super admin manages the catalog through. Telegram
    | pushes each update to the webhook; a request must carry the secret header
    | and come from the admin's numeric Telegram ID, or it gets an empty 200.
    |
    | These live in `.env` only, never the database, so a compromised admin
    | panel cannot hand the bot to someone else.
    |
    */

    'bot' => [
        'enabled' => (bool) env('TELEGRAM_BOT_ENABLED', false),
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'webhook_path_token' => env('TELEGRAM_WEBHOOK_PATH_TOKEN'),
        'api_url' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),

        // Minutes a button stays usable, and a "type the new value" prompt waits.
        'callback_ttl_minutes' => 15,
        'reply_ttl_minutes' => 10,
    ],

    'admin' => [
        'telegram_id' => env('TELEGRAM_ADMIN_TELEGRAM_ID'),
        'website_user_id' => env('TELEGRAM_ADMIN_WEBSITE_USER_ID'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | The same alert (same subject, same problem) is sent at most once in this
    | many hours.
    |
    */

    'alerts' => [
        'repeat_after_hours' => 6,

        // The shop's own time, for times written into alerts.
        'time_zone' => 'Asia/Kathmandu',
    ],

    /*
    |--------------------------------------------------------------------------
    | Supplier scanner
    |--------------------------------------------------------------------------
    |
    | A Node script driving a dedicated Telegram user account, started by the
    | scheduler. Limits keep the account's behaviour unhurried and the process
    | small next to the SSR server on the shared host.
    |
    */

    'scanner' => [
        'api_id' => env('TELEGRAM_API_ID'),
        'api_hash' => env('TELEGRAM_API_HASH'),
        'node_bin' => env('TELEGRAM_SCANNER_NODE_BIN'),
        'script' => base_path('bootstrap/telegram-scanner/scanner.cjs'),
        'storage_path' => storage_path('app/private/telegram'),

        // A recipe that walks nested category menus and their pages makes
        // hundreds of unhurried clicks, so a full scan can take most of an hour.
        'timeout_seconds' => 3600,

        // A catalog export also opens every product's own page for its
        // description, two unhurried clicks per product, so it gets longer.
        // The scheduler's lock on `suppliers:scan --due` (routes/console.php)
        // must outlast it.
        'details_timeout_seconds' => 7200,
        'memory_mb' => 128,
        'interval_minutes' => 60,
        'jitter_minutes' => 5,
        'min_delay_ms' => 2000,
        'max_delay_ms' => 5000,
        'max_messages' => 2000,
        'reply_wait_ms' => 15000,

        // Consecutive full scans an item must be missing from before it counts
        // as out of stock, so one glitchy scan raises no false alarm.
        'missing_scans_threshold' => 2,

        // A verified supplier's scan marks variants out of stock on its own,
        // unless at least `min_items` linked items, and more than `share` of
        // those that were in stock, sold out in that one scan. Then it only
        // alerts, as a broken recipe or bot is likelier than an empty shop.
        'mass_sell_out' => [
            'min_items' => 5,
            'share' => 0.5,
        ],
    ],

];

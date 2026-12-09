<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Server Side Rendering
    |--------------------------------------------------------------------------
    |
    | These options configures if and how Inertia uses Server Side Rendering
    | to pre-render each initial request made to your application's pages
    | so that server rendered HTML is delivered for the user's browser.
    |
    | See: https://inertiajs.com/server-side-rendering
    |
    */

    'ssr' => [
        'enabled' => env('INERTIA_SSR_ENABLED', true),

        // Passenger assigns the Node process its port at boot, so the address
        // Laravel dispatches renders to is environment-specific and must be
        // configurable without a code change.
        'url' => env('INERTIA_SSR_URL', 'http://127.0.0.1:13714'),

        // Seconds to wait for a render before falling back to client-side
        // rendering. Without it the HTTP client waits 30 seconds, as long as
        // PHP's own time limit, so a stalled render (a cold Vite dev server,
        // or a Node process still booting) ends the request with a fatal
        // "Maximum execution time" error instead of a client-rendered page.
        'timeout' => (int) env('INERTIA_SSR_TIMEOUT', 10),

        'bundle' => base_path('bootstrap/ssr/ssr.js'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | These options configure how Inertia discovers page components on the
    | filesystem. The paths and extensions are used to locate components
    | when rendering responses and during testing assertions.
    |
    */

    'pages' => [

        'paths' => [
            resource_path('js/pages'),
        ],

        'extensions' => [
            'js',
            'jsx',
            'svelte',
            'ts',
            'tsx',
            'vue',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Testing
    |--------------------------------------------------------------------------
    |
    | The values described here are used to locate Inertia components on the
    | filesystem. For instance, when using `assertInertia`, the assertion
    | attempts to locate the component as a file relative to the paths.
    |
    */

    'testing' => [

        'ensure_pages_exist' => true,

    ],

];

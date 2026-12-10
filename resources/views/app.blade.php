<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="light dark">
        {{-- Browser UI colour (mobile address bar, PWA title bar). The pair follows
             the OS for "system"; an explicit choice points both at that theme so the
             chrome matches the page whatever the OS says. These hex values are the
             sRGB form of `--background` in app.css, and `applyTheme` in
             use-appearance.tsx keeps them in step after a toggle. --}}
        @php($themeColors = ['light' => '#f9fafb', 'dark' => '#0b0d10'])
        <meta name="theme-color" media="(prefers-color-scheme: light)" content="{{ ($appearance ?? 'system') === 'dark' ? $themeColors['dark'] : $themeColors['light'] }}">
        <meta name="theme-color" media="(prefers-color-scheme: dark)" content="{{ ($appearance ?? 'system') === 'light' ? $themeColors['light'] : $themeColors['dark'] }}">

        {{-- Analytics. Production only, so local and test traffic stays out of the
             property.

             Both tags are injected after `load` rather than parsed in the head.
             gtag.js alone is ~167KB, larger than this app's own bundle, and two
             third-party origins competing with the app for bandwidth during first
             paint is the difference the shopper actually feels. The queue shims are
             defined immediately, so `gtag()` and `fbq()` are callable from the moment
             the page runs and every call still lands once the real script arrives. --}}
        @php($cspNonce = request()->attributes->get('csp_nonce'))
        @production
        <script @if($cspNonce) nonce="{{ $cspNonce }}" @endif>
            window.dataLayer = window.dataLayer || [];
            function gtag(){dataLayer.push(arguments);}
            gtag('js', new Date());
            gtag('config', 'G-1K0F7REGRV');

            !function(f,b,e,v,n,t,s)
            {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
            n.callMethod.apply(n,arguments):n.queue.push(arguments)};
            if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
            n.queue=[]}(window, document,'script');
            fbq('init', '2087629375156375');
            fbq('track', 'PageView');

            (function () {
                function load() {
                    ['https://www.googletagmanager.com/gtag/js?id=G-1K0F7REGRV',
                     'https://connect.facebook.net/en_US/fbevents.js'].forEach(function (src) {
                        var tag = document.createElement('script');
                        tag.async = true;
                        tag.src = src;
                        document.head.appendChild(tag);
                    });
                }

                if (document.readyState === 'complete') {
                    load();
                } else {
                    window.addEventListener('load', load, { once: true });
                }
            })();
        </script>
        @endproduction

        @php($siteName = config('app.name', 'Laravel'))
        @php($seo = array_replace([
            'name' => $siteName,
            'title' => $siteName,
            'description' => 'Shop digital goods, subscriptions, services, and physical products from Kharidai.',
            'image' => asset('kharidai_og.png'),
            'imageAlt' => $siteName.' marketplace preview',
            'imageType' => 'image/png',
            'imageWidth' => 1200,
            'imageHeight' => 630,
            'url' => request()->url(),
            'type' => 'website',
            'robots' => 'noindex,nofollow',
            'twitterCard' => 'summary_large_image',
            'updatedTime' => null,
            'jsonLd' => [],
        ], data_get($page, 'props.seo', [])))
        <x-inertia::head>
            <title>{{ $seo['title'] }}</title>
            <meta data-inertia="description" name="description" content="{{ $seo['description'] }}" />
            <meta data-inertia="robots" name="robots" content="{{ $seo['robots'] }}" />
            <link data-inertia="canonical" rel="canonical" href="{{ $seo['url'] }}" />
            <link data-inertia="image_src" rel="image_src" href="{{ $seo['image'] }}" />

            <meta data-inertia="og:type" property="og:type" content="{{ $seo['type'] }}" />
            <meta data-inertia="og:site_name" property="og:site_name" content="{{ $seo['name'] }}" />
            <meta data-inertia="og:title" property="og:title" content="{{ $seo['title'] }}" />
            <meta data-inertia="og:description" property="og:description" content="{{ $seo['description'] }}" />
            <meta data-inertia="og:image" property="og:image" content="{{ $seo['image'] }}" />
            @if(str_starts_with($seo['image'], 'https://'))
            <meta data-inertia="og:image:secure_url" property="og:image:secure_url" content="{{ $seo['image'] }}" />
            @endif
            @if(filled($seo['imageType']))
            <meta data-inertia="og:image:type" property="og:image:type" content="{{ $seo['imageType'] }}" />
            @endif
            @if(filled($seo['imageWidth']))
            <meta data-inertia="og:image:width" property="og:image:width" content="{{ $seo['imageWidth'] }}" />
            @endif
            @if(filled($seo['imageHeight']))
            <meta data-inertia="og:image:height" property="og:image:height" content="{{ $seo['imageHeight'] }}" />
            @endif
            <meta data-inertia="og:image:alt" property="og:image:alt" content="{{ $seo['imageAlt'] }}" />
            <meta data-inertia="og:url" property="og:url" content="{{ $seo['url'] }}" />
            @if(filled($seo['updatedTime']))
            <meta data-inertia="og:updated_time" property="og:updated_time" content="{{ $seo['updatedTime'] }}" />
            @endif

            <meta data-inertia="twitter:card" name="twitter:card" content="{{ $seo['twitterCard'] }}" />
            <meta data-inertia="twitter:title" name="twitter:title" content="{{ $seo['title'] }}" />
            <meta data-inertia="twitter:description" name="twitter:description" content="{{ $seo['description'] }}" />
            <meta data-inertia="twitter:image" name="twitter:image" content="{{ $seo['image'] }}" />
            <meta data-inertia="twitter:image:alt" name="twitter:image:alt" content="{{ $seo['imageAlt'] }}" />
            <meta data-inertia="twitter:url" name="twitter:url" content="{{ $seo['url'] }}" />
        </x-inertia::head>

        {{-- Structured data is rendered here, outside the Inertia-managed head, so
             that non-JavaScript crawlers see it in the initial HTML. JSON_HEX_TAG
             neutralises any `</script>` sequence coming from page content. --}}
        @if(filled($seo['jsonLd']))
        <script type="application/ld+json">
            @json([
                '@context' => 'https://schema.org',
                '@graph' => array_values($seo['jsonLd']),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        </script>
        @endif

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script @if($cspNonce) nonce="{{ $cspNonce }}" @endif>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- The page background, ahead of the stylesheet, so the very first paint is
             already the right theme. These two values mirror `--background` in
             app.css and have to be changed with it. --}}
        <style>
            html {
                background-color: oklch(0.985 0.002 250);
            }

            html.dark {
                background-color: oklch(0.16 0.006 250);
            }
        </style>

        <link rel="icon" type="image/png" href="/favicon-96x96.png" sizes="96x96" />
        <link rel="icon" type="image/svg+xml" href="/favicon.svg" />
        <link rel="shortcut icon" href="/favicon.ico" />
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png" />
        <meta name="apple-mobile-web-app-title" content="Kharidai" />
        <link rel="manifest" href="/site.webmanifest" />

        <script @if($cspNonce) nonce="{{ $cspNonce }}" @endif>
            if ('serviceWorker' in navigator) {
                window.addEventListener('load', function() {
                    navigator.serviceWorker.register('/sw.js');
                });
            }
        </script>

        {{-- One stylesheet, not two: each is render-blocking, and the second bought
             a whole extra round trip on an origin the browser has to resolve and
             negotiate TLS with before it can paint.

             The italic axis is dropped from every family. It doubles what Google
             serves, and `italic` appears only on a handful of admin labels, where
             the browser's synthesised oblique is indistinguishable. The families
             here are the ones app.css actually names: Geist (--font-sans), TikTok
             Sans (--font-heading) and JetBrains Mono (--font-mono). --}}
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Geist:wght@100..900&family=TikTok+Sans:opsz,wght@12..36,300..900&family=JetBrains+Mono:wght@400..600&display=swap" rel="stylesheet">

        @php($echoConfig = config('broadcasting.connections.pusher.frontend'))

        @if(filled($echoConfig['key'] ?? null))
        <script @if($cspNonce) nonce="{{ $cspNonce }}" @endif>
            window.EchoConfig = @js($echoConfig);
        </script>
        @endif

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
    </head>
    <body class="font-sans antialiased">
        @production
        <noscript><img height="1" width="1" style="display:none"
        src="https://www.facebook.com/tr?id=2087629375156375&ev=PageView&noscript=1"
        /></noscript>
        @endproduction

        <x-inertia::app />
    </body>
</html>

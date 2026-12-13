<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite as ViteManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Response;

/**
 * Emits baseline browser security headers, logout Clear-Site-Data, and a
 * report-only CSP with Reporting-Endpoints while staying compatible with
 * edge-cached guest pages.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $edgeCacheable = CacheGuestPagesAtEdge::mayCacheRequest($request);
        $nonce = $edgeCacheable ? null : base64_encode(random_bytes(16));

        if ($nonce !== null) {
            $request->attributes->set('csp_nonce', $nonce);
            Vite::useCspNonce($nonce);
        } else {
            $request->attributes->remove('csp_nonce');
            $this->clearViteCspNonce();
        }

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        // The microphone is the site's own, for voice search in the storefront
        // search bar; embedded frames from other origins still cannot use it.
        $response->headers->set('Permissions-Policy', 'camera=(), geolocation=(), microphone=(self)');

        if (app()->isProduction() && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // "storage" is left out on purpose: localStorage holds only the theme
        // choice and sw.js caches nothing, so clearing it would reset a
        // signed-out visitor's light/dark preference without removing any
        // account data.
        if ($request->routeIs('logout') && $request->isMethod('POST') && $response->getStatusCode() < 400) {
            $response->headers->set('Clear-Site-Data', '"cookies", "cache"');
        }

        $reportUrl = route('security.csp-report');
        $response->headers->set(
            'Reporting-Endpoints',
            sprintf('default="%s", csp-endpoint="%s"', $reportUrl, $reportUrl),
        );
        $response->headers->set(
            'Content-Security-Policy-Report-Only',
            $this->buildReportOnlyCsp($nonce, $nonce === null ? $this->inlineScriptHashes($response) : []),
        );

        return $response;
    }

    /**
     * Build the report-only CSP policy. Dynamic responses use a per-request
     * nonce with `'strict-dynamic'`; edge-cached guest responses omit nonces so
     * shared HTML never serves a stale token, and allow their inline scripts by
     * hash instead.
     *
     * Trusted Types is not required yet: Inertia's head manager and GSAP
     * SplitText write through `innerHTML`, so `require-trusted-types-for`
     * would report on every navigation until a default policy exists.
     *
     * @param  list<string>  $inlineScriptHashes
     */
    private function buildReportOnlyCsp(?string $nonce, array $inlineScriptHashes = []): string
    {
        $scriptSrc = $nonce !== null
            ? sprintf("script-src 'nonce-%s' 'strict-dynamic' 'report-sample'", $nonce)
            : implode(' ', [
                "script-src 'self' 'report-sample'",
                ...array_map(fn (string $hash): string => "'sha256-{$hash}'", $inlineScriptHashes),
                'https://www.googletagmanager.com',
                'https://connect.facebook.net',
            ]);

        $connectSources = [
            "'self'",
            'https://www.google-analytics.com',
            'https://region1.google-analytics.com',
            'https://www.facebook.com',
            'wss:',
        ];

        if (app()->isLocal()) {
            $connectSources[] = 'ws:';
        }

        return implode('; ', [
            "default-src 'self'",
            $scriptSrc,
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
            "font-src 'self' https://fonts.gstatic.com data:",
            "img-src 'self' data: blob: https:",
            'connect-src '.implode(' ', $connectSources),
            "object-src 'none'",
            "base-uri 'none'",
            "form-action 'self'",
            "frame-ancestors 'none'",
            'report-to csp-endpoint',
        ]);
    }

    /**
     * SHA-256 hashes of the executable inline scripts in an HTML response, so a
     * nonce-free cached page can still allow exactly the scripts it carries.
     * Data blocks (JSON, JSON-LD) are not executed and need no hash.
     *
     * @return list<string>
     */
    private function inlineScriptHashes(Response $response): array
    {
        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return [];
        }

        $content = $response->getContent();

        if (! is_string($content) || ! preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $content, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $hashes = [];

        foreach ($matches as [, $attributes, $body]) {
            if (preg_match('/\bsrc\s*=/i', $attributes) || preg_match('/\btype\s*=\s*["\']?application\/(ld\+)?json/i', $attributes) || trim($body) === '') {
                continue;
            }

            $hashes[] = base64_encode(hash('sha256', $body, true));
        }

        return array_values(array_unique($hashes));
    }

    /**
     * Reset any previously set nonce on the singleton Vite instance so an
     * edge-cacheable guest render never inherits a nonce from an earlier
     * request in the same PHP process (e.g. Octane or multi-request tests).
     */
    private function clearViteCspNonce(): void
    {
        $vite = Vite::getFacadeRoot();

        if (! $vite instanceof ViteManager) {
            return;
        }

        $property = new ReflectionProperty($vite, 'nonce');
        $property->setValue($vite, null);
    }
}

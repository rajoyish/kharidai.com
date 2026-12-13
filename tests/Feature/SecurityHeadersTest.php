<?php

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('sets baseline security headers on web responses', function () {
    $response = $this->get('/');

    $response->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups')
        ->assertHeader('Permissions-Policy', 'camera=(), geolocation=(), microphone=(self)')
        ->assertHeaderMissing('Strict-Transport-Security')
        ->assertHeaderMissing('Clear-Site-Data');

    $reportUrl = route('security.csp-report');
    expect($response->headers->get('Reporting-Endpoints'))
        ->toBe(sprintf('default="%s", csp-endpoint="%s"', $reportUrl, $reportUrl));
});

it('sets Strict-Transport-Security only on production HTTPS requests', function () {
    $originalEnv = app()->environment();
    app()['env'] = 'production';

    try {
        $httpResponse = $this->get('http://example.test/');
        $httpResponse->assertHeaderMissing('Strict-Transport-Security');

        $httpsResponse = $this->get('https://example.test/');
        $httpsResponse->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    } finally {
        app()['env'] = $originalEnv;
    }
});

it('sends Clear-Site-Data on logout without wiping the theme preference', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'))
        ->assertHeader('Clear-Site-Data', '"cookies", "cache"');
});

it('issues a per-request CSP nonce for dynamic responses and stamps inline scripts', function () {
    config(['edge-cache.enabled' => true]);
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/');

    $response->assertOk();

    $cspReportOnly = (string) $response->headers->get('Content-Security-Policy-Report-Only');
    expect($cspReportOnly)
        ->toContain("'strict-dynamic'")
        ->toContain("'report-sample'")
        ->toContain("object-src 'none'")
        ->toContain("base-uri 'none'")
        ->toContain("frame-ancestors 'none'")
        ->not->toContain('require-trusted-types-for')
        ->toContain('report-to csp-endpoint');

    preg_match("/'nonce-([^']+)'/", $cspReportOnly, $matches);
    expect($matches[1] ?? null)->not->toBeNull();

    $response->assertSee(sprintf('nonce="%s"', $matches[1]), false);
});

it('omits per-request nonces on edge-cached guest pages without leaking from earlier requests', function () {
    config(['edge-cache.enabled' => true, 'edge-cache.ttl' => 300]);

    // First warm a non-cacheable route that stamps a nonce on the Vite singleton.
    $this->get('/login')->assertOk();

    $response = $this->get('/');

    $response->assertOk();
    expect((string) $response->headers->get('Cache-Control'))
        ->toContain('public')
        ->toContain('s-maxage=300');
    expect($response->headers->get('Set-Cookie'))->toBeNull();

    $cspReportOnly = (string) $response->headers->get('Content-Security-Policy-Report-Only');
    expect($cspReportOnly)
        ->not->toContain("'nonce-")
        ->not->toContain("'strict-dynamic'")
        ->toContain("script-src 'self' 'report-sample'")
        ->not->toContain('require-trusted-types-for')
        ->toContain('report-to csp-endpoint');

    expect($response->getContent())->not->toContain('nonce="');

    // Every executable inline script on the cached page is allowed by its own hash.
    preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $response->getContent(), $scripts, PREG_SET_ORDER);
    $inlineScripts = array_filter(
        $scripts,
        fn (array $script): bool => ! str_contains($script[1], 'src=')
            && ! str_contains($script[1], 'application/json')
            && ! str_contains($script[1], 'application/ld+json')
            && trim($script[2]) !== '',
    );

    expect($inlineScripts)->not->toBeEmpty();

    foreach ($inlineScripts as $script) {
        expect($cspReportOnly)->toContain(sprintf("'sha256-%s'", base64_encode(hash('sha256', $script[2], true))));
    }
});

it('accepts CSP violation reports and strips query strings before logging', function () {
    Log::shouldReceive('info')
        ->once()
        ->with('CSP violation report', [
            'type' => 'csp-violation',
            'disposition' => 'report',
            'directive' => 'script-src-elem',
            'document_url' => 'https://kharidai.com/checkout',
            'blocked_url' => 'https://evil.example/inject.js',
            'sample' => 'alert(1)',
        ]);

    $payload = json_encode([[
        'type' => 'csp-violation',
        'url' => 'https://kharidai.com/checkout?token=secret-value#frag',
        'body' => [
            'disposition' => 'report',
            'effectiveDirective' => 'script-src-elem',
            'documentURL' => 'https://kharidai.com/checkout?token=secret-value#frag',
            'blockedURL' => 'https://evil.example/inject.js?api_key=123',
            'sample' => 'alert(1)',
        ],
    ]], JSON_THROW_ON_ERROR);

    $response = $this->call(
        'POST',
        route('security.csp-report'),
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/reports+json'],
        $payload,
    );

    $response->assertNoContent();
});

it('serves paginator links with expected HTML entity labels on paginated blog pages', function () {
    Post::factory()->count(15)->create([
        'is_published' => true,
        'published_at' => now()->subDay(),
    ]);

    $this->get(route('blog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Blog/Index')
            ->has('posts.links', fn (Assert $links) => $links
                ->where('0.label', '&laquo; Previous')
                ->where('1.label', '1')
                ->where('2.label', '2')
                ->where('3.label', 'Next &raquo;')
                ->etc(),
            ),
        );
});

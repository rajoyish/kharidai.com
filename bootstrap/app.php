<?php

use App\Http\Controllers\Security\CspReportController;
use App\Http\Controllers\Telegram\TelegramWebhookController;
use App\Http\Middleware\CacheGuestPagesAtEdge;
use App\Http\Middleware\EnsureUserIsNotBanned;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\UpdateLastActiveAt;
use App\Http\Middleware\VerifyTelegramWebhook;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // Outside the `web` group: Telegram sends no cookies and needs no
        // session or CSRF token. VerifyTelegramWebhook is the gate.
        then: function (): void {
            Route::post('telegram/webhook/{pathToken}', TelegramWebhookController::class)
                ->middleware(['throttle:120,1', VerifyTelegramWebhook::class])
                ->name('telegram.webhook');

            // Reporting API browsers send violation batches without cookies or
            // CSRF tokens; keep it outside `web` and rate-limited.
            Route::post('security/csp-report', CspReportController::class)
                ->middleware('throttle:60,1')
                ->name('security.csp-report');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'sidebar_collapsed_sections']);

        $middleware->validateCsrfTokens(except: [
            'webhooks/pocketsflow',
        ]);

        $middleware->web(append: [
            SecurityHeaders::class,
            HandleAppearance::class,
            // On every page, not only signed-in routes: a member banned mid-session
            // would otherwise keep reading members-only product details.
            EnsureUserIsNotBanned::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            UpdateLastActiveAt::class,
        ]);

        // Prepended, not appended: an appended middleware is the innermost one,
        // so its work on the way out happens before AddQueuedCookiesToResponse
        // puts the cookies back. Outermost is the only position from which the
        // finished response can be stripped.
        $middleware->web(prepend: [
            CacheGuestPagesAtEdge::class,
        ]);

        $middleware->alias([
            'admin' => IsAdmin::class,
            'not-banned' => EnsureUserIsNotBanned::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // JSON for the API, and for useHttp calls from a page (they ask for
        // JSON and are not Inertia visits), so a 422, 419 or 500 reaches
        // them as data instead of a redirect or an HTML error page.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || ($request->expectsJson() && ! $request->inertia()),
        );
    })->create();

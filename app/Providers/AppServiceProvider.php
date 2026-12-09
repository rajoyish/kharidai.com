<?php

namespace App\Providers;

use App\Listeners\EnforceEmailQuota;
use App\Listeners\LogSsrRenderFailure;
use App\Models\Order;
use App\Models\Product;
use App\Models\ServiceEngagement;
use App\Observers\OrderObserver;
use App\Observers\ProductObserver;
use App\Observers\ServiceEngagementObserver;
use App\Services\Backups\BackupProgress;
use App\Services\Mail\QuotaAwareMailManager;
use App\Services\Telegram\AdminBot\ActivityAlerts;
use App\Services\Telegram\AdminBot\BackupAlerts;
use App\Services\Telegram\AdminBot\CatalogAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Inertia\Ssr\SsrRenderFailed;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->registerQuotaAwareMailManager();
        $this->passEnvironmentToServe();
    }

    /**
     * Let `artisan serve` hand PHP's ini location and temp folder on to its
     * worker.
     *
     * The worker is a fresh `php -S` that receives only the environment
     * variables ServeCommand lists. Herd's are on that list; these are not:
     *
     * - PHPRC and PHP_INI_SCAN_DIR, which Flock's php uses to load its
     *   extensions. Without them the worker runs with no extensions at all, and
     *   the first request dies loading config/backup.php (`Class "ZipArchive"
     *   not found`).
     * - TEMP and TMP, where PHP on Windows puts uploaded files. Without them it
     *   falls back to the Windows folder, which it cannot write, so every
     *   upload is dropped ("unable to create a temporary file") and the backup
     *   import answers 422.
     */
    protected function passEnvironmentToServe(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        ServeCommand::$passthroughVariables = array_values(array_unique([
            ...ServeCommand::$passthroughVariables,
            'PHPRC',
            'PHP_INI_SCAN_DIR',
            'TEMP',
            'TMP',
        ]));
    }

    /**
     * Swap Laravel's mail manager for the one that counts what it sends.
     *
     * Done by extending the binding rather than rebinding it, because
     * MailServiceProvider is deferred: a plain singleton() here would be
     * overwritten the moment something resolved a mailer and loaded that provider.
     *
     * @see QuotaAwareMailManager
     */
    protected function registerQuotaAwareMailManager(): void
    {
        $this->app->extend('mail.manager', fn ($manager, $app): QuotaAwareMailManager => new QuotaAwareMailManager($app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Order::observe(OrderObserver::class);
        ServiceEngagement::observe(ServiceEngagementObserver::class);
        Product::observe(ProductObserver::class);

        $this->configureDefaults();
        $this->embedLogoInOutgoingMail();
        $this->renderErrorPagesThroughInertia();

        /*
         * The last line of defence on the free-tier send limits. Registered before
         * the logo listener has no bearing on order — both are MessageSending
         * listeners, but only this one returns a value, and a `false` from any of
         * them cancels the send.
         */
        Event::listen(MessageSending::class, EnforceEmailQuota::class);

        // Registered here rather than left to event discovery so it survives
        // `event:cache` and stays obvious: without a listener Inertia's SSR
        // failures go nowhere and the site quietly serves an empty root.
        Event::listen(SsrRenderFailed::class, LogSsrRenderFailure::class);

        // Supplier offer alerts for the admin Telegram bot. Subscribed here, and
        // kept out of app/Listeners, so event discovery cannot add it twice.
        Event::subscribe(CatalogAlerts::class);

        // New account and new order alerts for the same bot, kept out of
        // app/Listeners for the same reason.
        Event::subscribe(ActivityAlerts::class);

        // Backup failures and unhealthy backups, for the same bot.
        Event::subscribe(BackupAlerts::class);

        // The step a running backup has reached, for its progress bar.
        Event::subscribe(BackupProgress::class);
    }

    /**
     * Attach the logo to every outgoing email as an inline image.
     *
     * The mail layout's header renders it as <img src="cid:logo">. A cid rather
     * than a URL because Gmail's image proxy has to be able to fetch a URL, and
     * http://localhost never is — the logo would arrive broken in every email sent
     * from a dev machine. Embedding it in the message sidesteps that entirely.
     *
     * Done here, once, rather than per-Mailable: the header is shared by every
     * email we send, so a Mailable that forgot to embed the image would render a
     * broken cid. Hooking the send makes that impossible to get wrong.
     */
    /**
     * Render error responses as the app's own ErrorPage instead of Laravel's
     * plain ones.
     *
     * 403, 404, 419 and 429 carry the shared data (who is signed in) when the
     * request has a session, since the app itself is healthy. 500 and 503 render without it: resolving
     * shared data can be what failed. While debugging, a 500 falls through to
     * Laravel's exception page so the stack trace stays visible. API routes
     * keep their JSON errors.
     */
    protected function renderErrorPagesThroughInertia(): void
    {
        Inertia::handleExceptionsUsing(function (ExceptionResponse $response) {
            $status = $response->statusCode();
            $request = $response->request;

            // Mirrors bootstrap/app.php, which renders JSON errors for the API.
            if ($request->is('api/*')) {
                return null;
            }

            if (in_array($status, [403, 404, 419, 429], true)) {
                $page = $response->render('ErrorPage', ['status' => $status]);

                // Shared data reads the session, which a request that matched
                // no web route (or the framework's storage route) never started.
                return $request->hasSession() ? $page->withSharedData() : $page;
            }

            if (in_array($status, [500, 503], true) && ! config('app.debug')) {
                return $response->render('ErrorPage', ['status' => $status]);
            }

            return null;
        });
    }

    protected function embedLogoInOutgoingMail(): void
    {
        Event::listen(function (MessageSending $event): void {
            $logo = public_path('images/logo-email.png');

            if (! is_file($logo)) {
                return;
            }

            $event->message->embedFromPath($logo, 'logo');
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        $this->configureModels();

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Catch N+1 queries at the source. Prevention stays on everywhere so the same
     * rule holds in every environment, but a violation is only fatal while
     * developing — in production it is logged, because a page that renders one
     * query too many still beats a page that 500s.
     */
    protected function configureModels(): void
    {
        Model::preventLazyLoading();

        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
            // A custom callback replaces Laravel's default handler wholesale, so the
            // exemption it grants to unsaved and just-created models has to be
            // restated here — neither can have caused an N+1.
            if (! $model->exists || $model->wasRecentlyCreated) {
                return;
            }

            if (! app()->isProduction()) {
                throw new LazyLoadingViolationException($model, $relation);
            }

            $class = $model::class;

            Log::warning("Attempted to lazy load [{$relation}] on model [{$class}].");
        });
    }
}

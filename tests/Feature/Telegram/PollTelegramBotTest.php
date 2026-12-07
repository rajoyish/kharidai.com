<?php

use App\Models\User;
use App\Services\Telegram\AdminBot\AdminIdentity;
use App\Services\Telegram\BotApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $admin = User::factory()->create(['is_admin' => true]);
    config([
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => 222,
        'telegram.admin.website_user_id' => $admin->id,
    ]);
    $this->app->detectEnvironment(fn (): string => 'local');
});

/**
 * @param  list<array<string, mixed>>  $updates
 */
function fakeTelegramForPolling(array $updates, string $webhookUrl = ''): void
{
    Http::fake([
        '*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => $webhookUrl]]),
        '*/getUpdates' => Http::sequence()
            ->push(['ok' => true, 'result' => $updates])
            ->whenEmpty(Http::response(['ok' => true, 'result' => []])),
        '*' => Http::response(['ok' => true, 'result' => []]),
    ]);
}

function pollingMessage(int $updateId, int $fromId, string $text): array
{
    return ['update_id' => $updateId, 'message' => ['message_id' => $updateId, 'from' => ['id' => $fromId], 'chat' => ['id' => $fromId, 'type' => 'private'], 'text' => $text]];
}

it('hands waiting updates to the webhook, which answers only the admin', function () {
    fakeTelegramForPolling([pollingMessage(7, 222, '/batches'), pollingMessage(8, 999, '/batches')]);

    $this->artisan('telegram:poll', ['--once' => true])->assertSuccessful();

    $replies = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'));
    expect($replies)->toHaveCount(1)
        ->and($replies->first()[0]['chat_id'])->toBe(222);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/getUpdates') && $request['offset'] === 9);
});

it('refuses to run outside local development', function () {
    $this->app->detectEnvironment(fn (): string => 'production');
    fakeTelegramForPolling([pollingMessage(7, 222, '/batches')]);

    $this->artisan('telegram:poll', ['--once' => true])->assertFailed();

    Http::assertNothingSent();
});

it('refuses a bot that has a webhook registered', function () {
    fakeTelegramForPolling([pollingMessage(7, 222, '/batches')], 'https://example.com/telegram/webhook/x');

    $this->artisan('telegram:poll', ['--once' => true])->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/getUpdates'));
});

it('reports an unreachable Telegram API without logging the connection exception', function () {
    Http::preventStrayRequests();
    Http::fake(['*/getWebhookInfo' => Http::failedConnection('Connection failed for the private bot URL')]);
    Log::spy();

    $this->artisan('telegram:poll', ['--once' => true])->assertFailed();

    Log::shouldHaveReceived('warning')
        ->with('Telegram Bot API unreachable.', ['method' => 'getWebhookInfo'])
        ->once();
});

it('reports a Telegram API error without logging the remote response text', function () {
    Http::preventStrayRequests();
    Http::fake(['*/getWebhookInfo' => Http::response(['ok' => false, 'description' => 'Private request details'], 401)]);
    Log::spy();

    $this->artisan('telegram:poll', ['--once' => true])->assertFailed();

    Log::shouldHaveReceived('warning')
        ->with('Telegram Bot API call failed.', ['method' => 'getWebhookInfo', 'status' => 401])
        ->once();
});

it('keeps the persistent launcher when Telegram refuses the wordmark', function () {
    $chatId = app(AdminIdentity::class)->telegramId();
    Http::preventStrayRequests();
    Http::fake([
        '*/sendPhoto' => Http::response(['ok' => false], 400),
        '*/sendMessage' => Http::response(['ok' => true, 'result' => []]),
    ]);
    Log::spy();

    app(BotApi::class)->sendMenuLauncher($chatId, 'Open admin menu');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['chat_id'] === $chatId
        && $request['reply_markup']['is_persistent'] === true
        && $request['reply_markup']['keyboard'][0][0]['text'] === 'Open admin menu');
});

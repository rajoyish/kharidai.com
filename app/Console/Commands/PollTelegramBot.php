<?php

namespace App\Console\Commands;

use App\Services\Telegram\AdminBot\AdminIdentity;
use App\Services\Telegram\BotApi;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

/**
 * Local development only: fetches the admin bot's messages from Telegram and
 * hands each one to the webhook route, so a laptop needs no public address.
 *
 * Every update goes through the real webhook route, middleware included, so
 * the same checks apply as in production: the secret, the admin's account and
 * a private chat. Production always uses the webhook; this refuses to run
 * anywhere but APP_ENV=local.
 */
#[Signature('telegram:poll {--once : Handle what is waiting, then stop}')]
#[Description('Local only: fetch admin bot messages from Telegram instead of using a webhook.')]
class PollTelegramBot extends Command
{
    /** Seconds Telegram holds each request open while waiting for a message. */
    private const WAIT_SECONDS = 25;

    public function handle(BotApi $api, AdminIdentity $identity, Kernel $kernel): int
    {
        if (! app()->environment('local')) {
            $this->components->error('telegram:poll only runs with APP_ENV=local. Production uses the webhook.');

            return self::FAILURE;
        }

        if (! $identity->botIsEnabled()) {
            $this->components->error('The admin bot is off or not fully configured. Check the TELEGRAM_* settings in .env.');

            return self::FAILURE;
        }

        $webhookUrl = $api->webhookUrl();

        if ($webhookUrl === null) {
            $this->components->error('Telegram could not be reached. Check TELEGRAM_BOT_TOKEN and the network.');

            return self::FAILURE;
        }

        if ($webhookUrl !== '') {
            $this->components->error('This bot has a webhook registered, so Telegram will not hand out updates here. Use a separate bot for local testing.');

            return self::FAILURE;
        }

        $this->components->info($this->option('once') ? 'Handling waiting messages.' : 'Polling for admin bot messages. Press Ctrl+C to stop.');

        $offset = 0;

        do {
            foreach ($api->getUpdates($offset, $this->option('once') ? 0 : self::WAIT_SECONDS) as $update) {
                $offset = (int) ($update['update_id'] ?? 0) + 1;
                $this->forward($kernel, $update);
            }
        } while (! $this->option('once'));

        if ($offset > 0) {
            $api->getUpdates($offset, 0);
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function forward(Kernel $kernel, array $update): void
    {
        $request = Request::create(
            route('telegram.webhook', ['pathToken' => config('telegram.bot.webhook_path_token')], false),
            'POST',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => (string) config('telegram.bot.webhook_secret'),
            ],
            content: (string) json_encode($update),
        );

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $kind = isset($update['callback_query']) ? 'button' : 'message';
        $this->line(sprintf('  %s #%d → %d', $kind, (int) ($update['update_id'] ?? 0), $response->getStatusCode()));
    }
}

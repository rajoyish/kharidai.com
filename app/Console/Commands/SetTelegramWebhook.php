<?php

namespace App\Console\Commands;

use App\Services\Telegram\AdminBot\AdminIdentity;
use App\Services\Telegram\BotApi;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Points Telegram at the admin bot's webhook. Every deploy runs it; setting the
 * same URL and secret again changes nothing, so it is safe to repeat.
 */
#[Signature('telegram:set-webhook')]
#[Description('Register the admin bot webhook URL and secret with Telegram.')]
class SetTelegramWebhook extends Command
{
    public function handle(AdminIdentity $identity, BotApi $api): int
    {
        if (! $identity->botIsEnabled()) {
            $this->components->info('The admin bot is off or not fully configured; nothing to register.');

            return self::SUCCESS;
        }

        $url = route('telegram.webhook', ['pathToken' => config('telegram.bot.webhook_path_token')]);

        if (! $api->setWebhook($url, (string) config('telegram.bot.webhook_secret'))) {
            $this->components->error('Telegram refused the webhook. See storage/logs/laravel.log.');

            return self::FAILURE;
        }

        $this->components->info('Webhook registered.');

        return self::SUCCESS;
    }
}

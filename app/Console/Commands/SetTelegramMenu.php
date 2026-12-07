<?php

namespace App\Console\Commands;

use App\Services\Telegram\AdminBot\AdminBot;
use App\Services\Telegram\AdminBot\AdminIdentity;
use App\Services\Telegram\BotApi;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:set-menu')]
#[Description('Register the Telegram command menu for the configured admin chat.')]
class SetTelegramMenu extends Command
{
    public function handle(AdminIdentity $identity, BotApi $api): int
    {
        $chatId = $identity->telegramId();

        if (! $identity->botIsEnabled() || $chatId === null || $identity->websiteUser() === null) {
            $this->components->error('The admin bot is disabled, incomplete, or missing an active site admin.');

            return self::FAILURE;
        }

        if (! $api->setCommandMenu($chatId, AdminBot::MENU_COMMANDS)) {
            $this->components->error('Could not register the Telegram menu. See storage/logs/laravel.log.');

            return self::FAILURE;
        }

        $this->components->info('Telegram menu registered for the admin chat.');

        return self::SUCCESS;
    }
}

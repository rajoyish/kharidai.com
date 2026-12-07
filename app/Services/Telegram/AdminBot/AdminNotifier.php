<?php

namespace App\Services\Telegram\AdminBot;

use App\Services\Telegram\BotApi;
use Illuminate\Support\Facades\Cache;

/**
 * Sends alerts to the super admin's chat.
 *
 * An alert with a repeat key is sent at most once per configured window, so a
 * problem that every scan sees again does not flood the chat.
 */
class AdminNotifier
{
    public function __construct(
        private readonly BotApi $api,
        private readonly AdminIdentity $identity,
    ) {}

    /**
     * @return bool Whether the alert was sent.
     */
    public function send(BotReply $reply, ?string $repeatKey = null): bool
    {
        $chatId = $this->identity->telegramId();

        if (! $this->identity->botIsEnabled() || $chatId === null) {
            return false;
        }

        if ($repeatKey !== null && ! Cache::add(
            'telegram-bot:alert:'.$repeatKey,
            true,
            now()->addHours((int) config('telegram.alerts.repeat_after_hours')),
        )) {
            return false;
        }

        return $this->api->sendMessage($chatId, $reply->html, $reply->keyboard) !== null;
    }
}

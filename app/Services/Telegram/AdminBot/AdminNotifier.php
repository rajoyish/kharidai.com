<?php

namespace App\Services\Telegram\AdminBot;

use App\Exceptions\AdminAlertNotDelivered;
use App\Services\Telegram\BotApi;
use Illuminate\Support\Facades\Cache;

/**
 * Sends alerts to the super admin's chat.
 *
 * An alert with a repeat key is sent at most once per configured window, so a
 * problem that every scan sees again does not flood the chat.
 *
 * An alert about one thing that happened, such as a new order, is sent with
 * `sendOnce()` instead: exactly once, and retried by its queued job until
 * Telegram takes it.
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

    /**
     * Send an alert about one event, never twice for the same key.
     *
     * The key is claimed before sending, so a job run twice cannot repeat the
     * alert, and given back when Telegram refuses or cannot be reached, so the
     * job's retry can send it.
     *
     * @return bool Whether the alert was sent now; false when the bot is off
     *              or the alert went out before.
     *
     * @throws AdminAlertNotDelivered When Telegram did not take the alert.
     */
    public function sendOnce(BotReply $reply, string $key): bool
    {
        $chatId = $this->identity->telegramId();

        if (! $this->identity->botIsEnabled() || $chatId === null) {
            return false;
        }

        $cacheKey = 'telegram-bot:once:'.$key;

        if (! Cache::add($cacheKey, true, now()->addDays(30))) {
            return false;
        }

        if ($this->api->sendMessage($chatId, $reply->html, $reply->keyboard) === null) {
            Cache::forget($cacheKey);

            throw new AdminAlertNotDelivered("Telegram did not take the admin alert {$key}.");
        }

        return true;
    }
}

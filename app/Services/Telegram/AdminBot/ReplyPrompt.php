<?php

namespace App\Services\Telegram\AdminBot;

use Illuminate\Support\Facades\Cache;

/**
 * The field the admin was asked to type a new value for, if any.
 *
 * There is only one admin chat, so one pending prompt at a time is enough;
 * asking for another replaces it.
 */
class ReplyPrompt
{
    private const KEY = 'telegram-bot:reply-prompt';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function await(string $action, array $payload): void
    {
        Cache::put(self::KEY, ['action' => $action, 'payload' => $payload], now()->addMinutes((int) config('telegram.bot.reply_ttl_minutes')));
    }

    /**
     * @return array{action: string, payload: array<string, mixed>}|null
     */
    public function take(): ?array
    {
        $entry = Cache::pull(self::KEY);

        if (! is_array($entry) || ! is_string($entry['action'] ?? null) || ! is_array($entry['payload'] ?? null)) {
            return null;
        }

        return ['action' => $entry['action'], 'payload' => $entry['payload']];
    }

    public function cancel(): bool
    {
        return Cache::pull(self::KEY) !== null;
    }
}

<?php

namespace App\Services\Telegram\AdminBot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Holds what each inline button does.
 *
 * Telegram caps a button's callback data at 64 bytes, which no signed payload
 * fits in, so a button carries only a random ID and the action waits here.
 * Pulling it removes it, so a button works once and is forgotten after the
 * TTL: an old message cannot be replayed, and a forged ID matches nothing.
 */
class CallbackStore
{
    private const PREFIX = 'telegram-bot:callback:';

    /**
     * Store an action and return the callback data for its button.
     *
     * @param  array<string, mixed>  $payload
     */
    public function register(string $action, array $payload = [], ?string $confirm = null): string
    {
        $id = Str::random(24);

        Cache::put(self::PREFIX.$id, [
            'action' => $action,
            'payload' => $payload,
            'confirm' => $confirm,
        ], now()->addMinutes((int) config('telegram.bot.callback_ttl_minutes')));

        return 'a:'.$id;
    }

    /**
     * A ready-made button that runs an action.
     *
     * @param  array<string, mixed>  $payload
     * @return array{text: string, callback_data: string}
     */
    public function button(string $text, string $action, array $payload = [], ?string $confirm = null): array
    {
        return ['text' => $text, 'callback_data' => $this->register($action, $payload, $confirm)];
    }

    /**
     * The button that brings back the main admin menu.
     *
     * @return array{text: string, callback_data: string}
     */
    public function menuButton(): array
    {
        return $this->button('🏠 Menu', 'menu');
    }

    /**
     * Take an action out of the store; null when it expired, was already used
     * or never existed.
     *
     * @return array{action: string, payload: array<string, mixed>, confirm: string|null}|null
     */
    public function pull(string $callbackData): ?array
    {
        if (! str_starts_with($callbackData, 'a:')) {
            return null;
        }

        $entry = Cache::pull(self::PREFIX.substr($callbackData, 2));

        if (! is_array($entry) || ! is_string($entry['action'] ?? null) || ! is_array($entry['payload'] ?? null)) {
            return null;
        }

        return [
            'action' => $entry['action'],
            'payload' => $entry['payload'],
            'confirm' => is_string($entry['confirm'] ?? null) ? $entry['confirm'] : null,
        ];
    }
}

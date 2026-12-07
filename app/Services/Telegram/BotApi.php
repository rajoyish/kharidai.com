<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A thin client for the Telegram Bot API, used by the admin bot.
 *
 * Failures are logged and swallowed: a message that cannot be delivered must
 * never break the request or job that tried to send it.
 */
class BotApi
{
    /**
     * Whether the bot has what it needs to talk to Telegram.
     */
    public function isConfigured(): bool
    {
        return filled(config('telegram.bot.token'));
    }

    /**
     * @param  list<list<array<string, mixed>>>  $keyboard  Rows of inline keyboard buttons.
     * @return array<string, mixed>|null The sent message, or null when sending failed.
     */
    public function sendMessage(int|string $chatId, string $html, array $keyboard = [], bool $forceReply = false): ?array
    {
        $keyboard = $this->openableButtons($keyboard);
        $replyMarkup = match (true) {
            $forceReply => ['force_reply' => true],
            $keyboard !== [] => ['inline_keyboard' => $keyboard],
            default => null,
        };

        return $this->call('sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $replyMarkup,
        ], fn (mixed $value): bool => $value !== null));
    }

    public function sendMenuLauncher(int $chatId, string $label): void
    {
        $replyMarkup = [
            'keyboard' => [[['text' => $label, 'style' => 'success']]],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
        $caption = 'Tap the button below at any time to reopen the admin menu.';
        $logoPath = public_path('images/logo-email.png');

        if (is_readable($logoPath)) {
            $logo = file_get_contents($logoPath);

            if ($logo !== false && $this->call('sendPhoto', [
                'chat_id' => $chatId,
                'caption' => $caption,
                'reply_markup' => json_encode($replyMarkup, JSON_THROW_ON_ERROR),
            ], client: $this->client()->withOptions(['headers' => null])->acceptJson()->attach('photo', $logo, 'kharidai.png')) !== null) {
                return;
            }
        }

        $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $caption,
            'reply_markup' => $replyMarkup,
        ]);
    }

    /**
     * Replace a message's text and buttons in place.
     *
     * @param  list<list<array<string, mixed>>>  $keyboard
     * @return bool Whether Telegram changed the message; false when it is too
     *              old to edit, unchanged, or gone.
     */
    public function editMessageText(int|string $chatId, int $messageId, string $html, array $keyboard = []): bool
    {
        return $this->call('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => ['inline_keyboard' => $this->openableButtons($keyboard)],
        ]) !== null;
    }

    /**
     * Remove a message's buttons, keeping its text.
     */
    public function clearButtons(int|string $chatId, int $messageId): void
    {
        $this->call('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => []],
        ]);
    }

    /**
     * Acknowledge a button press, optionally with a short toast, or a popup
     * the admin must dismiss when $asPopup is set.
     */
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $asPopup = false): void
    {
        $this->call('answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackQueryId,
            'text' => $text,
            'show_alert' => $asPopup,
        ]));
    }

    /**
     * Point Telegram at the webhook. Idempotent: setting the same URL again
     * changes nothing.
     */
    public function setWebhook(string $url, string $secret): bool
    {
        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
            'max_connections' => 5,
        ]) !== null;
    }

    /**
     * @param  list<array{command: string, description: string}>  $commands
     */
    public function setCommandMenu(int $chatId, array $commands): bool
    {
        $result = $this->call('setMyCommands', [
            'scope' => ['type' => 'chat', 'chat_id' => $chatId],
            'commands' => $commands,
        ]);

        if (($result['value'] ?? null) !== true) {
            return false;
        }

        $result = $this->call('setChatMenuButton', [
            'chat_id' => $chatId,
            'menu_button' => ['type' => 'commands'],
        ]);

        return ($result['value'] ?? null) === true;
    }

    /**
     * The address Telegram posts updates to: an empty string when none is
     * set, or null when Telegram could not be asked.
     */
    public function webhookUrl(): ?string
    {
        $info = $this->call('getWebhookInfo', []);

        return $info === null ? null : (string) ($info['url'] ?? '');
    }

    /**
     * Updates waiting for the bot, for local polling instead of a webhook.
     * Waits up to $waitSeconds for one to arrive.
     *
     * @return list<array<string, mixed>>
     */
    public function getUpdates(int $offset, int $waitSeconds): array
    {
        $updates = $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $waitSeconds,
            'allowed_updates' => ['message', 'callback_query'],
        ], $waitSeconds + 10);

        return array_values(array_filter($updates ?? [], is_array(...)));
    }

    /**
     * The keyboard without link buttons Telegram cannot open.
     *
     * Telegram refuses a whole message when one link button points at a local
     * address such as http://localhost or a .test site, so on a development
     * machine those buttons are left out and the rest of the message is sent.
     *
     * @param  list<list<array<string, mixed>>>  $keyboard
     * @return list<list<array<string, mixed>>>
     */
    private function openableButtons(array $keyboard): array
    {
        $rows = array_map(
            fn (array $row): array => array_values(array_filter(
                $row,
                fn (array $button): bool => ! isset($button['url']) || $this->isPublicUrl((string) $button['url']),
            )),
            $keyboard,
        );

        return array_values(array_filter($rows, fn (array $row): bool => $row !== []));
    }

    private function isPublicUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === '' || ! str_contains($host, '.')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return ! str_ends_with($host, '.test') && ! str_ends_with($host, '.localhost') && ! str_ends_with($host, '.local');
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>|null The method's result, or null on any failure.
     */
    private function call(string $method, array $parameters, int $timeoutSeconds = 10, ?PendingRequest $client = null): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $response = ($client ?? $this->client())->timeout($timeoutSeconds)->post($method, $parameters);
        } catch (ConnectionException) {
            Log::warning('Telegram Bot API unreachable.', ['method' => $method]);

            return null;
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            Log::warning('Telegram Bot API call failed.', [
                'method' => $method,
                'status' => $response->status(),
            ]);

            return null;
        }

        $result = $response->json('result');

        return is_array($result) ? $result : ['value' => $result];
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('telegram.bot.api_url'), '/').'/bot'.config('telegram.bot.token').'/')
            ->asJson()
            ->acceptJson()
            ->timeout(10);
    }
}

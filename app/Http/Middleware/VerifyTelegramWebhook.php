<?php

namespace App\Http\Middleware;

use App\Services\Telegram\AdminBot\AdminIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets an update through to the admin bot only when Telegram sent it and it
 * comes from the super admin's private chat.
 *
 * Every refusal is the same empty 200: Telegram stops retrying, and a stranger
 * probing the URL or messaging the bot learns nothing, not even that it is
 * there.
 */
class VerifyTelegramWebhook
{
    public function __construct(private readonly AdminIdentity $identity) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isFromAdmin($request)) {
            return response('', 200);
        }

        return $next($request);
    }

    private function isFromAdmin(Request $request): bool
    {
        if (! $this->identity->botIsEnabled()) {
            return false;
        }

        $pathToken = (string) $request->route('pathToken');
        $secret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if (! hash_equals((string) config('telegram.bot.webhook_path_token'), $pathToken)
            || ! hash_equals((string) config('telegram.bot.webhook_secret'), $secret)) {
            return false;
        }

        $source = $request->input('message') ?? $request->input('callback_query');

        if (! is_array($source)) {
            return false;
        }

        $chat = isset($source['chat']) ? $source['chat'] : ($source['message']['chat'] ?? null);

        return $this->identity->isAdminTelegramId($source['from']['id'] ?? null)
            && is_array($chat)
            && ($chat['type'] ?? null) === 'private'
            // A private chat's id is the user's own; anything else is not the admin's chat.
            && $this->identity->isAdminTelegramId($chat['id'] ?? null);
    }
}

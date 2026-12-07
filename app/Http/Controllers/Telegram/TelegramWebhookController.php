<?php

namespace App\Http\Controllers\Telegram;

use App\Http\Controllers\Controller;
use App\Services\Telegram\AdminBot\AdminBot;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives the admin bot's updates from Telegram. VerifyTelegramWebhook has
 * already refused anything that is not from the super admin's private chat.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, AdminBot $bot): Response
    {
        $bot->handle($request->all());

        return response('', 200);
    }
}

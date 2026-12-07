<?php

namespace App\Services\Telegram\AdminBot;

use App\Models\User;

/**
 * Who the admin bot answers to, and whose name its changes are recorded under.
 *
 * Both come from `.env`, never the database: the Telegram account is matched
 * by its numeric ID, which cannot be changed or taken over like a username,
 * and the site account must still exist, still be an admin, and not be banned.
 */
class AdminIdentity
{
    /**
     * Whether the bot is switched on and fully configured.
     */
    public function botIsEnabled(): bool
    {
        return (bool) config('telegram.bot.enabled')
            && filled(config('telegram.bot.token'))
            && filled(config('telegram.bot.webhook_secret'))
            && filled(config('telegram.bot.webhook_path_token'))
            && $this->telegramId() !== null
            && filled(config('telegram.admin.website_user_id'));
    }

    /**
     * The super admin's numeric Telegram user ID, which is also their private
     * chat with the bot.
     */
    public function telegramId(): ?int
    {
        $id = config('telegram.admin.telegram_id');

        return is_numeric($id) ? (int) $id : null;
    }

    public function isAdminTelegramId(mixed $id): bool
    {
        return is_int($id) && $this->telegramId() !== null && $id === $this->telegramId();
    }

    /**
     * The site admin the bot acts as, or null when that account can no longer
     * act, which silences the bot.
     */
    public function websiteUser(): ?User
    {
        $userId = config('telegram.admin.website_user_id');
        $user = is_numeric($userId) ? User::query()->find((int) $userId) : null;

        if ($user === null || ! $user->is_admin || $user->banned_at !== null) {
            return null;
        }

        return $user;
    }
}

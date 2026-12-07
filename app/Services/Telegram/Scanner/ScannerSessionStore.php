<?php

namespace App\Services\Telegram\Scanner;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;

/**
 * The scanner account's session and standing, under storage/app/private/telegram.
 *
 * The session string is as powerful as the account's password, so it is only
 * ever on disk encrypted with APP_KEY, and only Laravel can read it. Deploys
 * leave storage/ in place; the directory is never served or committed.
 *
 * The account's standing (switched off after a ban) lives here too rather
 * than in the cache, which every deploy clears.
 */
class ScannerSessionStore
{
    public function hasSession(): bool
    {
        return $this->session() !== null;
    }

    public function session(): ?string
    {
        $path = $this->path('session.enc');

        if (! File::exists($path)) {
            return null;
        }

        try {
            $session = Crypt::decryptString((string) File::get($path));
        } catch (DecryptException) {
            return null;
        }

        return $session === '' ? null : $session;
    }

    public function saveSession(string $session): void
    {
        $this->ensureDirectory();
        File::put($this->path('session.enc'), Crypt::encryptString($session));
        @chmod($this->path('session.enc'), 0600);
    }

    public function forgetSession(): void
    {
        File::delete($this->path('session.enc'));
    }

    /**
     * Why scanning is switched off for every supplier, or null when it is on.
     */
    public function disabledReason(): ?string
    {
        $path = $this->path('account.json');

        if (! File::exists($path)) {
            return null;
        }

        $state = json_decode((string) File::get($path), true);

        return is_array($state) ? ($state['disabled_reason'] ?? null) : null;
    }

    public function disable(string $reason): void
    {
        $this->ensureDirectory();
        File::put($this->path('account.json'), (string) json_encode([
            'disabled_reason' => $reason,
            'disabled_at' => now()->toIso8601String(),
        ]));
    }

    public function enable(): void
    {
        File::delete($this->path('account.json'));
    }

    private function path(string $file): string
    {
        return rtrim((string) config('telegram.scanner.storage_path'), '/').'/'.$file;
    }

    private function ensureDirectory(): void
    {
        File::ensureDirectoryExists((string) config('telegram.scanner.storage_path'), 0700);
    }
}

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

    /**
     * The session, only on the install that logged it in.
     *
     * Telegram logs an account out when it sees one session used from two
     * places at once, so local and production must never share one. A
     * session.enc copied from another install (local may even decrypt
     * production's, through APP_PREVIOUS_KEYS) is never handed out: each
     * install logs in with its own session. A session saved before sessions
     * named their install is taken over by the first install that reads it.
     */
    public function session(): ?string
    {
        $stored = $this->stored();

        if ($stored === null || ($stored['home'] !== null && $stored['home'] !== $this->home())) {
            return null;
        }

        if ($stored['home'] === null) {
            $this->saveSession($stored['session']);
        }

        return $stored['session'];
    }

    /**
     * Why the stored session cannot be used here, when it belongs to another
     * install: the site it was logged in for.
     */
    public function foreignSessionReason(): ?string
    {
        $stored = $this->stored();

        if ($stored === null || $stored['home'] === null || $stored['home'] === $this->home()) {
            return null;
        }

        return 'The stored scanner session was logged in on another install ('.$stored['site'].'). Sharing one session logs the account out, so log this install in with its own: run `php artisan telegram:scanner-login` here.';
    }

    public function saveSession(string $session): void
    {
        $this->ensureDirectory();
        File::put($this->path('session.enc'), Crypt::encryptString((string) json_encode([
            'session' => $session,
            'home' => $this->home(),
            'site' => $this->site(),
        ])));
        @chmod($this->path('session.enc'), 0600);
    }

    /**
     * @return array{session: string, home: string|null, site: string|null}|null
     */
    private function stored(): ?array
    {
        $path = $this->path('session.enc');

        if (! File::exists($path)) {
            return null;
        }

        try {
            $plain = Crypt::decryptString((string) File::get($path));
        } catch (DecryptException) {
            return null;
        }

        $data = json_decode($plain, true);

        // Sessions saved before they named their install are the bare string.
        $stored = is_array($data)
            ? ['session' => (string) ($data['session'] ?? ''), 'home' => is_string($data['home'] ?? null) ? $data['home'] : null, 'site' => is_string($data['site'] ?? null) ? $data['site'] : null]
            : ['session' => $plain, 'home' => null, 'site' => null];

        return $stored['session'] === '' ? null : $stored;
    }

    /**
     * This install: the site it serves and the machine it runs on. Neither
     * travels with a copied storage directory.
     */
    private function home(): string
    {
        return hash('sha256', $this->site().'|'.gethostname());
    }

    private function site(): string
    {
        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.url'));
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

    /**
     * Take the right to use the session, without waiting. Returns the open
     * lock file to release with flock(LOCK_UN), or null when another process
     * holds it. The lock dies with the process that took it.
     *
     * @return resource|null
     */
    public function lock(): mixed
    {
        $this->ensureDirectory();
        $handle = fopen($this->path('session.lock'), 'c');

        if ($handle === false) {
            return null;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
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

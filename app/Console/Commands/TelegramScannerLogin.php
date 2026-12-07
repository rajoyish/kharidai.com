<?php

namespace App\Console\Commands;

use App\Services\Telegram\Scanner\ScannerProcess;
use App\Services\Telegram\Scanner\ScannerSessionStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Logs the dedicated scanner account into Telegram, once, over SSH.
 *
 * Use a separate Telegram account made for scanning, never a personal one:
 * Telegram may restrict accounts that automate bots. The code and 2FA
 * password are asked for interactively and never echoed or logged; the
 * resulting session is stored encrypted (see ScannerSessionStore).
 */
#[Signature('telegram:scanner-login {--logout : Forget the stored session}')]
#[Description('Log the supplier scanner account into Telegram.')]
class TelegramScannerLogin extends Command
{
    public function handle(ScannerProcess $process, ScannerSessionStore $sessions): int
    {
        if ($this->option('logout')) {
            $sessions->forgetSession();
            $this->components->info('Scanner session forgotten.');

            return self::SUCCESS;
        }

        if (! $this->input->isInteractive() || ! stream_isatty(STDIN)) {
            $this->components->error('This asks for the login code, so run it in your own terminal (not through a script, cron or the `!` prefix).');

            return self::FAILURE;
        }

        $phone = text('Scanner account phone number', placeholder: '+977…', required: true, validate: fn (string $value): ?string => preg_match('/^\+\d{8,15}$/', $value) === 1 ? null : 'Use international format, like +9779800000000.');

        $sent = $process->run(['mode' => 'send-code', 'phone' => $phone]);

        if (! $sent['ok']) {
            $this->components->error("{$sent['error_code']}: {$sent['error']}");

            return self::FAILURE;
        }

        $this->components->info($sent['result']['code_via_app'] ?? false ? 'Telegram sent a code to the account\'s app.' : 'Telegram sent a code by SMS.');

        $request = [
            'mode' => 'sign-in',
            'session' => $sessions->session(),
            'phone' => $phone,
            'phone_code_hash' => $sent['result']['phone_code_hash'] ?? '',
            'code' => text('Login code', required: true),
        ];

        $signedIn = $process->run($request);

        if (! $signedIn['ok'] && $signedIn['error_code'] === 'PASSWORD_NEEDED') {
            $signedIn = $process->run([...$request, 'session' => $sessions->session(), 'password' => password('Two-step verification password', required: true)]);
        }

        if (! $signedIn['ok']) {
            $this->components->error("{$signedIn['error_code']}: {$signedIn['error']}");

            return self::FAILURE;
        }

        $sessions->enable();
        $this->components->info('Logged in'.(filled($signedIn['result']['username'] ?? null) ? ' as @'.$signedIn['result']['username'] : '').'. Scanning can start.');

        return self::SUCCESS;
    }
}

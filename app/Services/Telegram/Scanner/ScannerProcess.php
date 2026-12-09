<?php

namespace App\Services\Telegram\Scanner;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Runs the Node scanner (resources/telegram-scanner) once and reads its
 * answer.
 *
 * The request, secrets included, goes in over stdin and never into argv or
 * the environment, where other processes on a shared host could read it. A
 * refreshed session the script reports is saved before anything else. The
 * process gets a memory cap and a hard time limit, so it can never starve
 * the SSR server next to it.
 */
class ScannerProcess
{
    /** Another run holds the scanner account: nothing was sent to Telegram. */
    public const BUSY = 'SCANNER_BUSY';

    public function __construct(
        private readonly NodeBinary $node,
        private readonly ScannerSessionStore $sessions,
    ) {}

    /**
     * @param  array<string, mixed>  $request
     * @param  int|null  $timeoutSeconds  Longer than the usual limit for a run that opens every product.
     * @return array{ok: bool, result: array<string, mixed>, error_code: string|null, error: string|null, seconds: int|null}
     */
    public function run(array $request, ?int $timeoutSeconds = null): array
    {
        $timeoutSeconds ??= (int) config('telegram.scanner.timeout_seconds');
        $script = (string) config('telegram.scanner.script');
        $node = $this->node->resolve();

        if ($node === null) {
            return $this->failure('NODE_MISSING', 'No Node binary found. Set TELEGRAM_SCANNER_NODE_BIN.');
        }

        if (! File::exists($script)) {
            return $this->failure('SCANNER_MISSING', 'The scanner is not built. Run `npm run build:scanner`.');
        }

        $request += [
            'api_id' => (int) config('telegram.scanner.api_id'),
            'api_hash' => (string) config('telegram.scanner.api_hash'),
        ];

        // Telegram invalidates a session it sees used from two connections at
        // once, which logs the scanner account out. The scheduler's lock only
        // covers scheduled runs, so every run (a manual scan, explore, a
        // login) takes this one. The OS releases it if PHP dies.
        $lock = $this->sessions->lock();

        if ($lock === null) {
            return $this->failure(self::BUSY, 'Another scan is using the scanner account right now. Try again when it finishes.');
        }

        try {
            return $this->runLocked($node, $script, $request, $timeoutSeconds);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array{ok: bool, result: array<string, mixed>, error_code: string|null, error: string|null, seconds: int|null}
     */
    private function runLocked(string $node, string $script, array $request, int $timeoutSeconds): array
    {
        try {
            $process = Process::input((string) json_encode($request))
                ->timeout($timeoutSeconds)
                ->run([$node, '--max-old-space-size='.(int) config('telegram.scanner.memory_mb'), $script]);
        } catch (ProcessTimedOutException) {
            return $this->failure('TIMEOUT', "The scan took longer than {$timeoutSeconds} seconds and was stopped.");
        }

        $result = null;
        $error = null;

        // Split on "\n" only: a byte-wise \R also matches 0x85, which sits
        // inside emoji such as ✅ and would cut an answer line in half.
        foreach (explode("\n", $process->output()) as $line) {
            $message = json_decode($line, true);

            if (! is_array($message) || ! isset($message['type'])) {
                continue;
            }

            match ($message['type']) {
                'session' => is_string($message['session'] ?? null) && $message['session'] !== '' ? $this->sessions->saveSession($message['session']) : null,
                'result' => $result = $message,
                'error' => $error = $message,
                default => null,
            };
        }

        if ($error !== null) {
            return $this->failure((string) ($error['code'] ?? 'UNKNOWN'), (string) ($error['message'] ?? 'The scanner failed.'), isset($error['seconds']) ? (int) $error['seconds'] : null);
        }

        if ($result === null) {
            return $this->failure('UNKNOWN', 'The scanner exited without an answer (exit code '.$process->exitCode().'). '.mb_substr(trim($process->errorOutput()), 0, 300));
        }

        return ['ok' => true, 'result' => $result, 'error_code' => null, 'error' => null, 'seconds' => null];
    }

    /**
     * @return array{ok: false, result: array<string, mixed>, error_code: string, error: string, seconds: int|null}
     */
    private function failure(string $code, string $message, ?int $seconds = null): array
    {
        return ['ok' => false, 'result' => [], 'error_code' => $code, 'error' => $message, 'seconds' => $seconds];
    }
}

<?php

namespace App\Services\Telegram\AdminBot;

use App\Enums\BackupType;
use App\Events\BackupArchiveDeleted;
use App\Events\BackupArchiveDownloaded;
use App\Events\BackupRunSucceeded;
use Carbon\CarbonInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Number;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\CleanupHasFailed;
use Spatie\Backup\Events\UnhealthyBackupWasFound;
use Throwable;

/**
 * Tells the super admin about backups: each one written (scheduled or asked
 * for), each archive downloaded or deleted from the panel, and every failure,
 * failed cleanup, or unhealthy result from the daily `backup:monitor` (none
 * from the last day, or too much storage used). spatie/laravel-backup's own
 * mail notifications are switched off in config/backup.php in favour of this.
 *
 * Downloads are announced because a full backup holds every customer record
 * and the server's .env, so one the admin did not make is worth knowing about.
 *
 * Not queued, unlike the other alerts: the failure events carry exceptions,
 * which cannot be serialized onto the queue. They are raised in the
 * background backup process or the scheduler, and the panel defers its
 * download and delete events until after the response, so no request waits
 * on Telegram. Failure alerts repeat at most once per alert window, so a
 * backup failing every night does not flood the chat. A Telegram outage is
 * logged and never breaks the backup flow.
 */
class BackupAlerts
{
    public function __construct(
        private readonly AdminNotifier $notifier,
    ) {}

    public function backupSucceeded(BackupRunSucceeded $event): void
    {
        $run = $event->run->loadMissing('requester:id,name');
        $seconds = $run->started_at !== null && $run->finished_at !== null
            ? (int) $run->started_at->diffInSeconds($run->finished_at, true)
            : null;

        $this->send(implode("\n", [
            '🟢 <b>'.$run->type->label().' backup done</b>',
            '📦 '.e((string) $run->file_name).' · '.$this->size((int) $run->size_bytes).($seconds !== null ? ' · '.$this->duration($seconds) : ''),
            '👤 '.($run->isScheduled() ? 'Daily schedule' : 'Asked for by '.e($run->requester->name ?? 'a deleted user')),
            '🕒 '.$this->time($run->finished_at),
        ]), onceKey: "backup-succeeded:{$run->id}");
    }

    public function archiveDownloaded(BackupArchiveDownloaded $event): void
    {
        $this->send(implode("\n", [
            '⬇️ <b>'.$event->type->label().' backup downloaded</b>',
            '📦 '.e($event->fileName).' · '.$this->size($event->sizeBytes),
            '👤 '.e($event->admin->name ?? 'Unknown admin'),
            '🕒 '.$this->time(null),
        ]));
    }

    public function archiveDeleted(BackupArchiveDeleted $event): void
    {
        $this->send(implode("\n", [
            '🗑️ <b>'.$event->type->label().' backup deleted</b>',
            '📦 '.e($event->fileName),
            '👤 '.e($event->admin->name ?? 'Unknown admin'),
            '🕒 '.$this->time(null),
        ]));
    }

    public function backupFailed(BackupHasFailed $event): void
    {
        $this->send(
            '🔴 <b>'.$this->label($event->backupName).' backup failed.</b>'."\n".e($this->short($event->exception->getMessage())),
            repeatKey: 'backup-failed:'.($event->backupName ?? 'unknown'),
        );
    }

    public function cleanupFailed(CleanupHasFailed $event): void
    {
        $this->send(
            '🟠 <b>Old '.mb_strtolower($this->label($event->backupName)).' backups could not be cleaned up.</b>'."\n".e($this->short($event->exception->getMessage())),
            repeatKey: 'backup-cleanup-failed:'.($event->backupName ?? 'unknown'),
        );
    }

    public function unhealthyBackupFound(UnhealthyBackupWasFound $event): void
    {
        $problems = $event->failureMessages
            ->map(fn (array $failure): string => '• '.e($this->short($failure['message'])))
            ->implode("\n");

        $this->send(
            '🟠 <b>'.$this->label($event->backupName).' backups need attention.</b>'."\n".$problems,
            repeatKey: 'backup-unhealthy:'.$event->backupName,
        );
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            BackupRunSucceeded::class => 'backupSucceeded',
            BackupArchiveDownloaded::class => 'archiveDownloaded',
            BackupArchiveDeleted::class => 'archiveDeleted',
            BackupHasFailed::class => 'backupFailed',
            CleanupHasFailed::class => 'cleanupFailed',
            UnhealthyBackupWasFound::class => 'unhealthyBackupFound',
        ];
    }

    /**
     * @param  string|null  $repeatKey  Send at most once per alert window.
     * @param  string|null  $onceKey  Send exactly once, ever.
     */
    private function send(string $html, ?string $repeatKey = null, ?string $onceKey = null): void
    {
        $reply = new BotReply($html, [[
            Keyboard::link('🗄️ Open backups', route('admin.backups.index')),
        ]]);

        try {
            $onceKey === null
                ? $this->notifier->send($reply, $repeatKey)
                : $this->notifier->sendOnce($reply, $onceKey);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function time(?CarbonInterface $time): string
    {
        return ($time ?? now())->copy()->setTimezone((string) config('telegram.alerts.time_zone'))->format(config('app.shop_time_format'));
    }

    private function size(int $bytes): string
    {
        return Number::fileSize($bytes, precision: $bytes >= 1024 * 1024 ? 1 : 0);
    }

    private function duration(int $seconds): string
    {
        return $seconds < 60 ? "{$seconds}s" : intdiv($seconds, 60).'m '.($seconds % 60).'s';
    }

    private function label(?string $backupName): string
    {
        return ($backupName === null ? null : BackupType::fromBackupName($backupName)?->label()) ?? 'The';
    }

    private function short(string $message): string
    {
        return mb_strimwidth(trim($message), 0, 600, '…');
    }
}

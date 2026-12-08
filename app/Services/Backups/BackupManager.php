<?php

namespace App\Services\Backups;

use App\Enums\BackupRunStatus;
use App\Enums\BackupStage;
use App\Enums\BackupType;
use App\Events\BackupRunSucceeded;
use App\Models\BackupRun;
use App\Models\User;
use Carbon\CarbonInterface;
use Exception;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\BackupDestination\Backup;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Exceptions\BackupFailed;
use Spatie\Backup\Tasks\Backup\BackupJobFactory;
use Spatie\Backup\Tasks\Cleanup\CleanupJob;
use Spatie\Backup\Tasks\Cleanup\CleanupStrategy;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatusFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Backups for Admin → Backups and the daily schedule, on top of
 * spatie/laravel-backup.
 *
 * A backup never runs inside a web request: dumping the database and zipping
 * the uploads can outlast shared hosting's request time limit, and a killed
 * request would leave half a zip behind. The panel and the schedule only
 * record a pending BackupRun; `backups:process`, started in the background by
 * the scheduler, claims it and does the work (the same shape as supplier
 * catalog exports). Only one backup runs at a time.
 *
 * Archives are found by listing the backups disk, never by a path from the
 * request, so a download or delete can only ever reach a real backup.
 */
class BackupManager
{
    /**
     * A running backup older than this died with its process and is marked
     * failed, so a new one can be asked for. The dump's own timeout is 10
     * minutes; zipping the uploads takes a fraction of that.
     */
    public const STALE_AFTER_MINUTES = 60;

    /**
     * How often the scheduler starts `backups:process` (routes/console.php
     * runs it every minute), so a queued backup knows when it will start.
     */
    public const PROCESS_EVERY_MINUTES = 1;

    /** Backup file names, as BackupJob::FILENAME_FORMAT writes them. */
    public const FILE_NAME_PATTERN = '[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{2}-[0-9]{2}-[0-9]{2}\.zip';

    /**
     * Ask for a backup at the next scheduler run.
     *
     * @return string|null Why it cannot be queued, or null when it is.
     */
    public function request(BackupType $type, ?User $admin): ?string
    {
        $this->failStaleRuns();

        if (BackupRun::query()->whereIn('status', [BackupRunStatus::Pending, BackupRunStatus::Running])->exists()) {
            return 'A backup is already queued or running. Wait for it to finish.';
        }

        BackupRun::query()->create([
            'type' => $type,
            'status' => BackupRunStatus::Pending,
            'requested_by' => $admin?->id,
        ]);

        return null;
    }

    /**
     * The scheduler tick that picks up a backup queued at this moment.
     */
    public static function startsAt(CarbonInterface $requestedAt): CarbonInterface
    {
        return $requestedAt->copy()->addSecond()->ceilMinutes(self::PROCESS_EVERY_MINUTES);
    }

    public function hasPendingRun(): bool
    {
        return BackupRun::query()->where('status', BackupRunStatus::Pending)->exists();
    }

    /**
     * Take the backup waiting longest. The claim is a conditional update, so
     * two processes can never run the same backup.
     */
    public function claimNext(): ?BackupRun
    {
        $this->failStaleRuns();

        $candidates = BackupRun::query()
            ->where('status', BackupRunStatus::Pending)
            ->oldest('id')
            ->pluck('id');

        foreach ($candidates as $id) {
            $claimed = BackupRun::query()
                ->whereKey($id)
                ->where('status', BackupRunStatus::Pending)
                ->update(['status' => BackupRunStatus::Running, 'stage' => BackupStage::Starting, 'started_at' => now()]);

            if ($claimed === 1) {
                return BackupRun::query()->whereKey($id)->firstOrFail();
            }
        }

        return null;
    }

    /**
     * Make the backup a claimed run asked for, and record how it went. A
     * failure is logged, reported to the admin bot through BackupHasFailed,
     * and kept on the run for the panel; it is never thrown.
     *
     * A scheduled backup that succeeds is followed by retention cleanup, so
     * old archives cannot fill the hosting quota.
     */
    public function run(BackupRun $run): void
    {
        try {
            $backup = $this->backUpNow($run->type, $run->started_at ?? now());
        } catch (Throwable $exception) {
            $this->fail($run, $exception);

            return;
        }

        $run->update([
            'status' => BackupRunStatus::Succeeded,
            'file_name' => basename($backup->path()),
            'size_bytes' => (int) $backup->sizeInBytes(),
            'error' => null,
            'finished_at' => now(),
        ]);

        BackupRunSucceeded::dispatch($run);

        if ($run->isScheduled()) {
            try {
                $this->clean();
            } catch (Throwable) {
                // CleanupJob already logged it and raised CleanupHasFailed.
            }
        }
    }

    /**
     * Make a backup in this process and return its archive. Throws when it
     * fails; callers decide how to report that. Used by run() and, before it
     * wipes the local database, by BackupImporter.
     *
     * @throws Exception
     */
    public function backUpNow(BackupType $type, ?CarbonInterface $at = null): Backup
    {
        $fileName = ($at ?? now())->format('Y-m-d-H-i-s').'.zip';
        $job = BackupJobFactory::createFromConfig($this->config($type));

        if ($type === BackupType::Database) {
            $job->dontBackupFilesystem();
        }

        $job->disableSignals()->setFilename($fileName)->run();

        return $this->find($type, $fileName)
            ?? throw new Exception('The archive was not found on the backups disk after it was written.');
    }

    /**
     * Delete old archives by the retention policy in config/backup.php. The
     * newest backup of each kind is always kept.
     *
     * @throws Exception When a destination cannot be cleaned.
     */
    public function clean(): void
    {
        $destinations = collect(BackupType::cases())->map(fn (BackupType $type): BackupDestination => $this->destination($type));

        (new CleanupJob($destinations, app(CleanupStrategy::class)))->run();
    }

    /**
     * Every archive on the backups disk, newest first.
     *
     * @return list<array{type: string, type_label: string, file_name: string, size_bytes: int, created_at: string}>
     */
    public function backups(): array
    {
        $archives = [];

        foreach (BackupType::cases() as $type) {
            foreach ($this->destination($type)->backups() as $backup) {
                $archives[] = [
                    'type' => $type->value,
                    'type_label' => $type->label(),
                    'file_name' => basename($backup->path()),
                    'size_bytes' => (int) $backup->sizeInBytes(),
                    'created_at' => $backup->date()->toIso8601String(),
                ];
            }
        }

        usort($archives, fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));

        return $archives;
    }

    /**
     * The archive of this kind with this file name, looked up in the disk's
     * listing so no request value is ever used as a path.
     */
    public function find(BackupType $type, string $fileName): ?Backup
    {
        return $this->destination($type)->fresh()->backups()
            ->first(fn (Backup $backup): bool => basename($backup->path()) === $fileName);
    }

    /**
     * @return bool Whether the archive is gone.
     */
    public function delete(Backup $backup): bool
    {
        $backup->delete();

        return ! $backup->exists();
    }

    public function download(BackupType $type, Backup $backup): StreamedResponse
    {
        $downloadName = $type->backupName().'-'.basename($backup->path());

        return Storage::disk($this->diskName())->download($backup->path(), $downloadName, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Each kind of backup checked against the health rules in
     * config/backup.php, as `backup:monitor` checks them.
     *
     * @return list<array{type: string, type_label: string, is_reachable: bool, is_healthy: bool, problems: list<string>, used_storage_bytes: int, count: int, newest_at: string|null}>
     */
    public function health(): array
    {
        $statuses = [];

        foreach (BackupDestinationStatusFactory::createForMonitorConfig(Config::fromArray(config('backup'))->monitoredBackups) as $status) {
            $destination = $status->backupDestination();
            $type = BackupType::fromBackupName($destination->backupName());
            $isHealthy = $status->isHealthy();
            $isReachable = $destination->isReachable();
            $backups = $isReachable ? $destination->backups() : null;

            $problems = [];

            foreach ($status->failureMessages() as $failure) {
                $problems[] = $failure['message'];
            }

            $statuses[] = [
                'type' => $type->value ?? $destination->backupName(),
                'type_label' => $type?->label() ?? $destination->backupName(),
                'is_reachable' => $isReachable,
                'is_healthy' => $isHealthy,
                'problems' => $problems,
                'used_storage_bytes' => (int) ($backups?->size() ?? 0),
                'count' => $backups?->count() ?? 0,
                'newest_at' => $backups?->newest()?->date()->toIso8601String(),
            ];
        }

        return $statuses;
    }

    public function destination(BackupType $type): BackupDestination
    {
        return BackupDestination::create($this->diskName(), $type->backupName());
    }

    /**
     * The absolute path of an archive, for tools that need a real file.
     */
    public function absolutePath(Backup $backup): string
    {
        return Storage::disk($this->diskName())->path($backup->path());
    }

    public function diskName(): string
    {
        return (string) config('backup.backup.destination.disks.0');
    }

    /**
     * The package config with this kind's backup name, so it writes to its
     * own folder.
     */
    private function config(BackupType $type): Config
    {
        $settings = config('backup');
        $settings['backup']['name'] = $type->backupName();

        return Config::fromArray($settings);
    }

    private function failStaleRuns(): void
    {
        BackupRun::query()
            ->where('status', BackupRunStatus::Running)
            ->where('started_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update([
                'status' => BackupRunStatus::Failed,
                'error' => 'The backup stopped before it finished, most likely killed by the host. Try again.',
                'finished_at' => now(),
            ]);
    }

    private function fail(BackupRun $run, Throwable $exception): void
    {
        report($exception);

        $cause = $exception instanceof BackupFailed && $exception->getPrevious() !== null ? $exception->getPrevious() : $exception;

        if ($cause instanceof Exception) {
            event(new BackupHasFailed($cause, $this->diskName(), $run->type->backupName()));
        }

        $run->update([
            'status' => BackupRunStatus::Failed,
            'error' => mb_substr(trim($cause->getMessage()) ?: $cause::class, 0, 1000),
            'finished_at' => now(),
        ]);
    }
}

<?php

namespace App\Services\Backups;

use App\Enums\BackupRunStatus;
use App\Enums\BackupStage;
use App\Models\BackupRun;
use Illuminate\Events\Dispatcher;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\BackupZipWasCreated;
use Spatie\Backup\Events\DumpingDatabase;

/**
 * Records on the running BackupRun the step spatie/laravel-backup has
 * reached, for the progress bar in Admin → Backups. Only one backup runs at a
 * time, so the running row is the one to update; a backup made outside a run
 * (the import's safety backup) finds none and records nothing.
 *
 * Subscribed in AppServiceProvider and kept out of app/Listeners, so event
 * discovery cannot register it twice.
 */
class BackupProgress
{
    public function dumpingDatabase(DumpingDatabase $event): void
    {
        $this->reached(BackupStage::DumpingDatabase);
    }

    public function manifestCreated(BackupManifestWasCreated $event): void
    {
        $this->reached(BackupStage::ZippingFiles);
    }

    public function zipCreated(BackupZipWasCreated $event): void
    {
        $this->reached(BackupStage::SavingArchive);
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            DumpingDatabase::class => 'dumpingDatabase',
            BackupManifestWasCreated::class => 'manifestCreated',
            BackupZipWasCreated::class => 'zipCreated',
        ];
    }

    private function reached(BackupStage $stage): void
    {
        BackupRun::query()
            ->where('status', BackupRunStatus::Running)
            ->update(['stage' => $stage]);
    }
}

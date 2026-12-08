<?php

namespace App\Console\Commands;

use App\Enums\BackupRunStatus;
use App\Services\Backups\BackupManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs the backups queued from Admin → Backups and the daily schedule.
 *
 * The scheduler starts it in the background only while a backup is waiting,
 * so an idle minute costs one query rather than a PHP process. It is a CLI
 * process, so shared hosting's web request time limit does not apply.
 */
#[Signature('backups:process')]
#[Description('Run the backups waiting in Admin → Backups, one at a time.')]
class ProcessBackupRuns extends Command
{
    public function handle(BackupManager $backups): int
    {
        @set_time_limit(0);

        $hasFailed = false;

        while (($run = $backups->claimNext()) !== null) {
            $backups->run($run);
            $run->refresh();

            if ($run->status === BackupRunStatus::Failed) {
                $hasFailed = true;
                $this->components->error("{$run->type->label()} backup failed: {$run->error}");

                continue;
            }

            $this->components->info("{$run->type->label()} backup written: {$run->file_name}.");
        }

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}

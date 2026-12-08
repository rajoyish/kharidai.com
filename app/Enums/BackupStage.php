<?php

namespace App\Enums;

/**
 * The step a running backup has reached, reported by the backup process as
 * spatie/laravel-backup works through it (see BackupProgress).
 */
enum BackupStage: string
{
    /** Claimed; building the job. */
    case Starting = 'starting';

    /** mysqldump is writing the database. */
    case DumpingDatabase = 'dumping_database';

    /** The dump and the files are being zipped. */
    case ZippingFiles = 'zipping_files';

    /** The finished zip is being copied to the backups disk. */
    case SavingArchive = 'saving_archive';

    public function label(): string
    {
        return match ($this) {
            self::Starting => 'Starting',
            self::DumpingDatabase => 'Dumping the database',
            self::ZippingFiles => 'Zipping files',
            self::SavingArchive => 'Saving the archive',
        };
    }

    /**
     * How far along the bar this step starts. Zipping gets the widest share:
     * on a full backup it is where the time goes.
     */
    public function percent(): int
    {
        return match ($this) {
            self::Starting => 5,
            self::DumpingDatabase => 15,
            self::ZippingFiles => 40,
            self::SavingArchive => 90,
        };
    }
}

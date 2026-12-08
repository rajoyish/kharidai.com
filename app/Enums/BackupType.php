<?php

namespace App\Enums;

/**
 * What a backup holds. Each kind is written to its own folder on the backups
 * disk, so retention cleanup and health checks treat them separately: a
 * database-only backup taken on demand can never push a full one out.
 */
enum BackupType: string
{
    /** The database plus everything git does not hold: `.env` and storage/app. */
    case Full = 'full';

    /** The database dump alone. */
    case Database = 'database';

    public function label(): string
    {
        return match ($this) {
            self::Full => 'Full',
            self::Database => 'Database only',
        };
    }

    /**
     * The backup name, which is also the folder on the backups disk.
     */
    public function backupName(): string
    {
        $name = (string) config('backup.backup.name');

        return match ($this) {
            self::Full => $name,
            self::Database => $name.'-database',
        };
    }

    public static function fromBackupName(string $backupName): ?self
    {
        foreach (self::cases() as $type) {
            if ($type->backupName() === $backupName) {
                return $type;
            }
        }

        return null;
    }
}

<?php

namespace App\Enums;

enum BackupRunStatus: string
{
    /** Waiting for the next scheduler run. */
    case Pending = 'pending';

    /** The background process is dumping and zipping. */
    case Running = 'running';

    /** The archive is on the backups disk. */
    case Succeeded = 'succeeded';

    /** The backup failed; `error` says why. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Queued',
            self::Running => 'Running',
            self::Succeeded => 'Succeeded',
            self::Failed => 'Failed',
        };
    }

    public function isInFlight(): bool
    {
        return $this === self::Pending || $this === self::Running;
    }
}

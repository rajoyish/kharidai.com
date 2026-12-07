<?php

namespace App\Enums;

enum SupplierCatalogExportStatus: string
{
    /** Waiting for the next scheduler run. */
    case Pending = 'pending';

    /** The dry-run scan is reading the supplier's bot. */
    case Running = 'running';

    /** Items are stored and the file can be downloaded. */
    case Ready = 'ready';

    /** The scan failed or read nothing; `error` says why. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Queued',
            self::Running => 'Scanning',
            self::Ready => 'Ready',
            self::Failed => 'Failed',
        };
    }

    public function isInFlight(): bool
    {
        return $this === self::Pending || $this === self::Running;
    }
}

<?php

namespace App\Enums;

enum CatalogEnrichmentStatus: string
{
    /** Waiting for the next scheduler run. */
    case Pending = 'pending';

    /** The model is writing the items. */
    case Running = 'running';

    /** The enriched file is stored; `check` says whether it passes upload. */
    case Ready = 'ready';

    /** The run stopped; `error` says why. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Queued',
            self::Running => 'Enriching',
            self::Ready => 'Ready',
            self::Failed => 'Failed',
        };
    }

    public function isInFlight(): bool
    {
        return $this === self::Pending || $this === self::Running;
    }
}

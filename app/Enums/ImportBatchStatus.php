<?php

namespace App\Enums;

enum ImportBatchStatus: string
{
    /** Waiting for review; some items may already be applied. */
    case Pending = 'pending';

    /** Every item was applied or skipped. */
    case Applied = 'applied';

    /** Thrown away without changing the catalog. */
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Applied => 'Applied',
            self::Rejected => 'Rejected',
        };
    }
}

<?php

namespace App\Enums;

/**
 * What an import batch item says about the supplier's catalog.
 */
enum ImportItemKind: string
{
    /** An item not yet linked to the catalog. */
    case New = 'new';

    /** A linked item whose name, price or stock changed. */
    case Changed = 'changed';

    /** A linked item the supplier no longer lists. */
    case Missing = 'missing';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Changed => 'Changed',
            self::Missing => 'Disappeared',
        };
    }

    /**
     * Whether applying the item needs the admin to choose where it goes.
     */
    public function needsDecision(): bool
    {
        return $this === self::New;
    }
}

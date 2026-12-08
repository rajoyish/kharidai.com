<?php

namespace App\Enums;

/**
 * What a re-pick of a variant's supplier may do to the variant's own stock.
 */
enum StockSync
{
    /** Only tell the admin; they decide. */
    case AlertOnly;

    /** Mark out of stock and restock without asking (a verified supplier's scan). */
    case Apply;

    /**
     * Restock without asking, but only alert about a sell-out. A verified
     * scan in which too much sold out at once may be a broken bot, not an
     * empty shelf.
     */
    case RestockOnly;

    public function mayMarkOutOfStock(): bool
    {
        return $this === self::Apply;
    }

    public function mayRestock(): bool
    {
        return $this !== self::AlertOnly;
    }
}

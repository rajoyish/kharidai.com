<?php

namespace App\Events;

use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A supplier has a variant again that was marked out of stock. `wasApplied`
 * says whether it was restocked on its own (a verified supplier's scan, after
 * a scan took it down) or is still out of stock and waits for an admin.
 */
class VariantOffersRestocked implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public ProductVariant $variant,
        public SupplierOffer $offer,
        public bool $wasApplied = false,
    ) {}
}

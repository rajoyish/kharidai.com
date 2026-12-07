<?php

namespace App\Events;

use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A variant now buys from a different supplier, because the old offer ran
 * out, a cheaper one appeared, or an admin pinned one.
 */
class ActiveOfferChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public ProductVariant $variant,
        public SupplierOffer $offer,
        public ?int $previousSupplierId,
    ) {}
}

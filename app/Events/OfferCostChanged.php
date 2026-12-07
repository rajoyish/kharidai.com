<?php

namespace App\Events;

use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The supplier a variant buys from now charges a different number of credits.
 * The selling price is unchanged until an admin reprices it.
 */
class OfferCostChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public ProductVariant $variant,
        public SupplierOffer $offer,
        public ?string $previousCostCredits,
    ) {}
}

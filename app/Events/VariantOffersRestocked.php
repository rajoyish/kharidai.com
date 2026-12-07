<?php

namespace App\Events;

use App\Models\ProductVariant;
use App\Models\SupplierOffer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A supplier has a variant again while the variant is still marked out of
 * stock. It is not restocked automatically: an admin decides.
 */
class VariantOffersRestocked implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public ProductVariant $variant,
        public SupplierOffer $offer,
    ) {}
}

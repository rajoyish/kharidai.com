<?php

namespace App\Events;

use App\Models\ProductVariant;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * No supplier has a variant that was listed as in stock. `wasApplied` says
 * whether it was marked out of stock on its own (a verified supplier's scan)
 * or is still listed and waits for an admin.
 */
class VariantOffersExhausted implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public ProductVariant $variant,
        public bool $wasApplied = false,
    ) {}
}

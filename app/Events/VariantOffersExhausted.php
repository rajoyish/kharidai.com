<?php

namespace App\Events;

use App\Models\ProductVariant;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * No supplier has a variant that is still listed as in stock. It is not marked
 * out of stock automatically: an admin decides.
 */
class VariantOffersExhausted implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductVariant $variant) {}
}

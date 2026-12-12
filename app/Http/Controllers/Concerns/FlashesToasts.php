<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Product;
use Inertia\Inertia;

/**
 * Flashes a one-off toast for the next Inertia page, which the frontend's
 * `useFlashToast()` hook renders.
 */
trait FlashesToasts
{
    /**
     * @param  'success'|'error'|'info'|'warning'  $type
     * @param  bool  $shouldPersist  Keep it on screen until dismissed, for a
     *                               message too long to read in a few seconds.
     * @param  array{label: string, url: string}|null  $action  A button on the toast that visits the URL.
     */
    protected function toast(string $type, string $message, bool $shouldPersist = false, ?array $action = null): void
    {
        Inertia::flash('toast', array_filter([
            'type' => $type,
            'message' => $message,
            'persist' => $shouldPersist ?: null,
            'action' => $action,
        ]));
    }

    /**
     * A "View on storefront" toast action for a product, or null while the
     * storefront would 404 for it (hidden, or out of stock).
     *
     * @return array{label: string, url: string}|null
     */
    protected function storefrontAction(Product $product): ?array
    {
        $product = $product->fresh() ?? $product;

        if (! $product->isPurchasable()) {
            return null;
        }

        return ['label' => 'View on storefront', 'url' => route('products.show', $product)];
    }
}

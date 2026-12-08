<?php

namespace App\Http\Controllers\Concerns;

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
     */
    protected function toast(string $type, string $message, bool $shouldPersist = false): void
    {
        Inertia::flash('toast', array_filter([
            'type' => $type,
            'message' => $message,
            'persist' => $shouldPersist ?: null,
        ]));
    }
}

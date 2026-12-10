<?php

namespace App\Services\CatalogImport;

use App\Models\ImportBatch;
use Illuminate\Support\Str;

/**
 * What building an import batch did: the new batch, if any, plus the items
 * that went elsewhere so the admin is told instead of losing them silently.
 */
final readonly class ImportBuildResult
{
    /**
     * @param  ImportBatch|null  $batch  The new batch, or null when nothing needed a new review.
     * @param  int  $refreshedCount  New items already waiting in an earlier batch whose proposal this import updated.
     * @param  list<string>  $heldKeys  Keys already waiting in an earlier batch as a change or a disappearance, left as they are.
     * @param  list<string>  $ignoredKeys  Keys an admin skipped before, left out because ignored items were not included.
     * @param  list<string>  $soldOutKeys  Keys not yet in the catalog that are sold out at the supplier, left out until they are back in stock.
     */
    public function __construct(
        public ?ImportBatch $batch,
        public int $refreshedCount = 0,
        public array $heldKeys = [],
        public array $ignoredKeys = [],
        public array $soldOutKeys = [],
    ) {}

    /**
     * Say what the upload did, including the items that did not go into the
     * new batch. A batch created from an AI enrichment reports the same way.
     */
    public function message(): string
    {
        $isUnchanged = $this->batch === null && $this->refreshedCount === 0 && $this->heldKeys === [] && $this->ignoredKeys === [] && $this->soldOutKeys === [];

        if ($isUnchanged) {
            return 'Nothing new: the catalog already matches this file.';
        }

        $sentences = [$this->batch === null ? 'No new batch.' : 'Batch created. Review it below.'];

        if ($this->refreshedCount > 0) {
            $sentences[] = trans_choice('{1} Updated 1 item already waiting in an earlier batch.|[2,*] Updated :count items already waiting in an earlier batch.', $this->refreshedCount);
        }

        if ($this->heldKeys !== []) {
            $sentences[] = trans_choice('{1} Left out 1 item already waiting in an earlier batch as a change: review that batch first.|[2,*] Left out :count items already waiting in an earlier batch as changes: review that batch first.', count($this->heldKeys));
        }

        if ($this->ignoredKeys !== []) {
            $sentences[] = trans_choice('{1} Left out 1 item skipped before (:keys). Upload again with “Include items skipped before” to review it.|[2,*] Left out :count items skipped before (:keys). Upload again with “Include items skipped before” to review them.', count($this->ignoredKeys), [
                // Keys come from the supplier's file unchanged, so they can name a coin.
                'keys' => Str::limit(app(CreditTextSanitizer::class)->clean(implode(', ', $this->ignoredKeys)), 120),
            ]);
        }

        if ($this->soldOutKeys !== []) {
            $sentences[] = trans_choice('{1} Left out 1 sold-out item that is not in the catalog yet.|[2,*] Left out :count sold-out items that are not in the catalog yet.', count($this->soldOutKeys));
        }

        return implode(' ', $sentences);
    }
}

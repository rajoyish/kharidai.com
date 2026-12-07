<?php

namespace App\Models;

use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ImportBatchItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One supplier item in an import batch and what approving it will do.
 *
 * The payload is the item as the supplier lists it, already cleaned of coin
 * names: `name`, `cost_credits`, `in_stock`, and for new items the proposed
 * `product` (title, type, one-paragraph description), `variant` (name,
 * details, members-only details) and optional purchase-only `guide`. Changed
 * items also carry `previous` values.
 *
 * @property int $id
 * @property int $import_batch_id
 * @property ImportItemKind $kind
 * @property string $supplier_item_key
 * @property array<string, mixed> $payload
 * @property list<int>|null $suggested_variant_ids
 * @property ImportItemDecision|null $decision
 * @property int|null $target_product_id
 * @property int|null $target_variant_id
 * @property array<string, mixed>|null $pricing_override
 * @property ImportItemStatus $status
 * @property string|null $error
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property ImportBatch $batch
 */
#[Fillable(['import_batch_id', 'kind', 'supplier_item_key', 'payload', 'suggested_variant_ids', 'decision', 'target_product_id', 'target_variant_id', 'pricing_override', 'status', 'error'])]
class ImportBatchItem extends Model
{
    /** @use HasFactory<ImportBatchItemFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ImportItemKind::class,
            'payload' => 'array',
            'suggested_variant_ids' => 'array',
            'decision' => ImportItemDecision::class,
            'pricing_override' => 'array',
            'status' => ImportItemStatus::class,
        ];
    }

    public function isPending(): bool
    {
        return $this->status === ImportItemStatus::Pending;
    }

    /**
     * What a waiting item may become: a changed or missing item follows the
     * supplier or is skipped, and a sold-out new item cannot add to the catalog.
     *
     * @return list<ImportItemDecision>
     */
    public function allowedDecisions(): array
    {
        return match (true) {
            $this->kind !== ImportItemKind::New => [ImportItemDecision::Apply, ImportItemDecision::Skip],
            $this->isSoldOut() => [ImportItemDecision::Link, ImportItemDecision::Skip],
            default => [ImportItemDecision::Link, ImportItemDecision::NewVariant, ImportItemDecision::NewProduct, ImportItemDecision::Skip],
        };
    }

    /**
     * Whether the supplier listed this item as sold out when it was last seen.
     */
    public function isSoldOut(): bool
    {
        return ! (bool) ($this->payload['in_stock'] ?? false);
    }

    /**
     * @return BelongsTo<ImportBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}

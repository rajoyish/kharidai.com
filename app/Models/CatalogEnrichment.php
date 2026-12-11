<?php

namespace App\Models;

use App\Enums\CatalogEnrichmentStatus;
use App\Enums\CatalogEnrichmentTrigger;
use Carbon\CarbonImmutable;
use Database\Factories\CatalogEnrichmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One AI enrichment run: of a supplier's catalog export, or of new items a
 * scan found. Its checked file goes into a review batch; see CatalogEnricher.
 *
 * @property int $id
 * @property int $supplier_id
 * @property CatalogEnrichmentTrigger $trigger
 * @property list<array{key: string, name: string, cost_credits: string, in_stock: bool, supplier_title?: string|null, supplier_description?: string|null}>|null $items
 * @property int|null $import_batch_id
 * @property int|null $requested_by
 * @property CatalogEnrichmentStatus $status
 * @property string|null $model
 * @property string|null $error
 * @property CarbonImmutable|null $requested_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int|null $process_id
 * @property string|null $process_host
 * @property int $items_total
 * @property int $items_done
 * @property int $requests_count
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int|null $last_run_seconds
 * @property array<string, mixed>|null $result
 * @property array{passed: bool, items_count: int, errors: list<array{item: int|null, key: string|null, name: string|null, messages: list<string>}>, warnings: list<string>}|null $check
 * @property list<array{key: string, name: string, decision: string, target: string|null, note: string|null}>|null $review_plan
 * @property array{items: array<string, array{name: string, answer: array<string, mixed>}>, categories: list<array{name: string, type: string|null}>}|null $answers The model's answers by item key, saved after every request.
 * @property CarbonImmutable|null $source_read_at
 * @property CarbonImmutable|null $dismissed_at When the admin cleared this failed run from the Imports page.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property Supplier $supplier
 * @property User|null $requester
 * @property ImportBatch|null $importBatch
 */
#[Fillable(['supplier_id', 'trigger', 'items', 'import_batch_id', 'requested_by', 'status', 'model', 'error', 'requested_at', 'started_at', 'finished_at', 'process_id', 'process_host', 'items_total', 'items_done', 'requests_count', 'input_tokens', 'output_tokens', 'last_run_seconds', 'result', 'check', 'review_plan', 'answers', 'source_read_at', 'dismissed_at'])]
class CatalogEnrichment extends Model
{
    /** @use HasFactory<CatalogEnrichmentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CatalogEnrichmentStatus::class,
            'trigger' => CatalogEnrichmentTrigger::class,
            'items' => 'array',
            'requested_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'process_id' => 'integer',
            'items_total' => 'integer',
            'items_done' => 'integer',
            'requests_count' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'last_run_seconds' => 'integer',
            'result' => 'array',
            'check' => 'array',
            'review_plan' => 'array',
            'answers' => 'array',
            'source_read_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }

    public function hasResult(): bool
    {
        return $this->result !== null;
    }

    /**
     * The stored file's items.
     *
     * @return list<array<string, mixed>>
     */
    public function resultItems(): array
    {
        $items = $this->result['items'] ?? [];

        return is_array($items) ? array_values(array_filter($items, is_array(...))) : [];
    }

    /**
     * The names of the categories the stored file declares.
     *
     * @return list<string>
     */
    public function declaredCategoryNames(): array
    {
        $categories = $this->result['categories'] ?? [];

        return is_array($categories)
            ? array_values(array_filter(array_map(fn (mixed $category): mixed => is_array($category) ? ($category['name'] ?? null) : null, $categories), is_string(...)))
            : [];
    }

    /**
     * Whether the stored file passes every upload rule.
     */
    public function passedCheck(): bool
    {
        return $this->hasResult() && ($this->check['passed'] ?? false) === true;
    }

    /**
     * Named like the local agent's output, so a downloaded file reads the same
     * whichever way it was enriched.
     */
    public function downloadName(): string
    {
        return Str::slug($this->supplier->name).'-batch-'.($this->source_read_at ?? now())->format('Ymd-His').'.enriched.json';
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<ImportBatch, $this>
     */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }

    /**
     * Whether the run enriches the supplier's export, not a scan's new items.
     */
    public function isOfExport(): bool
    {
        return $this->items === null;
    }
}

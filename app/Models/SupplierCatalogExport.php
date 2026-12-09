<?php

namespace App\Models;

use App\Enums\SupplierCatalogExportStatus;
use Carbon\CarbonImmutable;
use Database\Factories\SupplierCatalogExportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A supplier's catalog as a dry-run scan read it, waiting to be downloaded as
 * an import file (schema version 1) for a local agent to enrich.
 *
 * There is at most one per supplier. A new request replaces the request
 * columns; `items` and the columns about them keep the last successful scan
 * until another one succeeds. See SupplierBatchExporter.
 *
 * @property int $id
 * @property int $supplier_id
 * @property int|null $requested_by
 * @property SupplierCatalogExportStatus $status
 * @property bool $full_catalog
 * @property string|null $error
 * @property CarbonImmutable|null $requested_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int|null $last_run_seconds
 * @property list<array{key: string, name: string, cost_credits: string, in_stock: bool, supplier_title?: string|null, supplier_description?: string|null}>|null $items
 * @property bool $items_full_catalog
 * @property int $unpriced_count
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property Supplier $supplier
 * @property User|null $requester
 */
#[Fillable(['supplier_id', 'requested_by', 'status', 'full_catalog', 'error', 'requested_at', 'started_at', 'finished_at', 'last_run_seconds', 'items', 'items_full_catalog', 'unpriced_count', 'read_at'])]
class SupplierCatalogExport extends Model
{
    /** @use HasFactory<SupplierCatalogExportFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SupplierCatalogExportStatus::class,
            'full_catalog' => 'boolean',
            'requested_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'last_run_seconds' => 'integer',
            'items' => 'array',
            'items_full_catalog' => 'boolean',
            'unpriced_count' => 'integer',
            'read_at' => 'datetime',
        ];
    }

    /**
     * Whether a file can be downloaded: the last successful scan, even while a
     * newer export is queued or after it failed.
     */
    public function hasFile(): bool
    {
        return $this->items !== null;
    }

    /**
     * The name the file downloads as. The setup prompt in Admin → Imports
     * quotes it, so the agent is pointed at the right file.
     */
    public function downloadName(): string
    {
        return Str::slug($this->supplier->name).'-batch-'.($this->read_at ?? now())->format('Ymd-His').'.json';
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
}

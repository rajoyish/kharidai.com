<?php

namespace App\Models;

use App\Enums\ImportBatchSource;
use App\Enums\ImportBatchStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supplier catalog waiting for review. See the create_import_batches
 * migration for why batches replace PHP seeders.
 *
 * @property int $id
 * @property int $supplier_id
 * @property ImportBatchSource $source
 * @property ImportBatchStatus $status
 * @property int|null $created_by
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property Supplier $supplier
 * @property User|null $creator
 * @property User|null $reviewer
 */
#[Fillable(['supplier_id', 'source', 'status', 'created_by', 'reviewed_by', 'reviewed_at'])]
class ImportBatch extends Model
{
    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory;

    use MassPrunable;

    /**
     * Days a rejected batch is kept: it changed nothing, so it is only clutter
     * once reviewed.
     */
    public const KEEP_REJECTED_DAYS = 7;

    /**
     * Days an applied batch is kept, as a readable record of recent imports.
     * The catalog's own audit log keeps what approval changed.
     */
    public const KEEP_APPLIED_DAYS = 30;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => ImportBatchSource::class,
            'status' => ImportBatchStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === ImportBatchStatus::Pending;
    }

    /**
     * Finished batches only: one waiting for review is rejected instead, so
     * no review is thrown away by accident.
     */
    public function canBeDeleted(): bool
    {
        return ! $this->isPending();
    }

    /**
     * Finished batches past their keeping time, deleted daily by
     * `model:prune`. Their items go with them (cascade); AI runs that made
     * them keep their record without the link. Waiting batches are never
     * pruned.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('status', ImportBatchStatus::Rejected)->where('updated_at', '<', now()->subDays(self::KEEP_REJECTED_DAYS)))
            ->orWhere(fn (Builder $query) => $query->where('status', ImportBatchStatus::Applied)->where('updated_at', '<', now()->subDays(self::KEEP_APPLIED_DAYS))));
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<ImportBatchItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ImportBatchItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}

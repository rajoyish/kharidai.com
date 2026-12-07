<?php

namespace App\Models;

use App\Enums\CatalogChangeSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One catalog change made by automation or the admin bot, with the values
 * before and after. Rows are only ever added, never edited.
 *
 * @property int $id
 * @property int|null $user_id
 * @property CatalogChangeSource $source
 * @property string $auditable_type
 * @property int $auditable_id
 * @property string $action
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property CarbonImmutable|null $created_at
 * @property User|null $user
 * @property Model|null $auditable
 */
#[Fillable(['user_id', 'source', 'auditable_type', 'auditable_id', 'action', 'before', 'after'])]
class CatalogAuditLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => CatalogChangeSource::class,
            'before' => 'array',
            'after' => 'array',
        ];
    }

    /**
     * Record a change to a catalog record.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(Model $auditable, string $action, CatalogChangeSource $source, ?User $user, ?array $before, ?array $after): self
    {
        return self::create([
            'user_id' => $user?->id,
            'source' => $source,
            'auditable_type' => $auditable->getMorphClass(),
            'auditable_id' => $auditable->getKey(),
            'action' => $action,
            'before' => $before,
            'after' => $after,
        ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }
}

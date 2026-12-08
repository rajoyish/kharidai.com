<?php

namespace App\Models;

use App\Enums\BackupRunStatus;
use App\Enums\BackupStage;
use App\Enums\BackupType;
use Carbon\CarbonImmutable;
use Database\Factories\BackupRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One backup asked for from Admin → Backups or by the daily schedule, and
 * how it went. See BackupManager.
 *
 * @property int $id
 * @property BackupType $type
 * @property BackupRunStatus $status
 * @property BackupStage|null $stage
 * @property int|null $process_id
 * @property string|null $process_host
 * @property int|null $requested_by
 * @property string|null $file_name
 * @property int|null $size_bytes
 * @property string|null $error
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property User|null $requester
 */
#[Fillable(['type', 'status', 'stage', 'process_id', 'process_host', 'requested_by', 'file_name', 'size_bytes', 'error', 'started_at', 'finished_at'])]
class BackupRun extends Model
{
    /** @use HasFactory<BackupRunFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => BackupType::class,
            'status' => BackupRunStatus::class,
            'stage' => BackupStage::class,
            'process_id' => 'integer',
            'size_bytes' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Whether the daily schedule asked for it rather than an admin.
     */
    public function isScheduled(): bool
    {
        return $this->requested_by === null;
    }
}

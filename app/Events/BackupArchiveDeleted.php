<?php

namespace App\Events;

use App\Enums\BackupType;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An admin deleted a backup archive from Admin → Backups.
 */
class BackupArchiveDeleted
{
    use Dispatchable;

    public function __construct(
        public BackupType $type,
        public string $fileName,
        public ?User $admin,
    ) {}
}

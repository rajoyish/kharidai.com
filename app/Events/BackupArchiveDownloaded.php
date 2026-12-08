<?php

namespace App\Events;

use App\Enums\BackupType;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An admin downloaded a backup archive. Announced because a full backup
 * holds every customer record and the server's .env.
 */
class BackupArchiveDownloaded
{
    use Dispatchable;

    public function __construct(
        public BackupType $type,
        public string $fileName,
        public int $sizeBytes,
        public ?User $admin,
    ) {}
}

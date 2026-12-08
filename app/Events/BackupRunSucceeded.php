<?php

namespace App\Events;

use App\Models\BackupRun;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A backup asked for in Admin → Backups or by the daily schedule was written
 * to the backups disk.
 */
class BackupRunSucceeded
{
    use Dispatchable;

    public function __construct(public BackupRun $run) {}
}

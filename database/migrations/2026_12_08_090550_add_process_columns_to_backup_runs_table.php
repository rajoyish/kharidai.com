<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The process that claimed a backup, so a run whose process has died is
     * marked failed as soon as it is noticed instead of after the stale
     * cutoff (see BackupManager::failAbandonedRuns).
     */
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->unsignedInteger('process_id')->nullable()->after('stage');
            $table->string('process_host')->nullable()->after('process_id');
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->dropColumn(['process_id', 'process_host']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the progress bars in Admin → Backups and Admin → Imports read.
     *
     * `backup_runs.stage` is the step a running backup has reached, written by
     * the backup process itself (see BackupProgress). Exports have no steps to
     * report, so `supplier_catalog_exports.last_run_seconds` keeps how long the
     * supplier's last successful export took, as the estimate for the next.
     */
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->string('stage', 30)->nullable()->after('status');
        });

        Schema::table('supplier_catalog_exports', function (Blueprint $table) {
            $table->unsignedInteger('last_run_seconds')->nullable()->after('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->dropColumn('stage');
        });

        Schema::table('supplier_catalog_exports', function (Blueprint $table) {
            $table->dropColumn('last_run_seconds');
        });
    }
};

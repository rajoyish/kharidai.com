<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track a scan from "Scan now" to its result, so the supplier page can
     * show it queued, then running, against how long the last one took.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->timestamp('scan_requested_at')->nullable()->after('next_scan_at');
            $table->timestamp('scan_started_at')->nullable()->after('scan_requested_at');
            $table->unsignedInteger('last_scan_seconds')->nullable()->after('scan_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['scan_requested_at', 'scan_started_at', 'last_scan_seconds']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where each supplier's scheduled scan stands: when it last succeeded,
     * what last went wrong, when it runs next, and how long Telegram asked us
     * to back off.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->timestamp('last_scanned_at')->nullable()->after('default_rounding');
            $table->timestamp('next_scan_at')->nullable()->after('last_scanned_at');
            $table->timestamp('scan_paused_until')->nullable()->after('next_scan_at');
            $table->string('last_scan_error_code', 40)->nullable()->after('scan_paused_until');
            $table->string('last_scan_error', 500)->nullable()->after('last_scan_error_code');
            $table->timestamp('last_scan_error_at')->nullable()->after('last_scan_error');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn([
                'last_scanned_at',
                'next_scan_at',
                'scan_paused_until',
                'last_scan_error_code',
                'last_scan_error',
                'last_scan_error_at',
            ]);
        });
    }
};

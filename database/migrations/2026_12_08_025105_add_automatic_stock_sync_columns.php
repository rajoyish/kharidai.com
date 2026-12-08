<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A verified supplier's scans change variant stock without asking. The
     * variant remembers when a scan took it off sale, so a later scan only
     * ever restocks what a scan took down, never what an admin switched off.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->boolean('is_verified')->default(false)->after('scan_enabled');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->timestamp('auto_out_of_stock_at')->nullable()->after('in_stock');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('auto_out_of_stock_at');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('is_verified');
        });
    }
};

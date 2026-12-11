<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the admin cleared a failed run from the Imports page. The row is
     * kept, because the enricher still reads recent failures to skip and
     * resume items.
     */
    public function up(): void
    {
        Schema::table('catalog_enrichments', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable()->after('source_read_at');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_enrichments', function (Blueprint $table) {
            $table->dropColumn('dismissed_at');
        });
    }
};

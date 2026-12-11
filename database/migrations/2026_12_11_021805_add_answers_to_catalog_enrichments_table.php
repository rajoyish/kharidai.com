<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The model's answers, saved after every request, so a run that stops
     * keeps what was paid for and a later run carries on from there.
     */
    public function up(): void
    {
        Schema::table('catalog_enrichments', function (Blueprint $table) {
            $table->longText('answers')->nullable()->after('review_plan');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_enrichments', function (Blueprint $table) {
            $table->dropColumn('answers');
        });
    }
};

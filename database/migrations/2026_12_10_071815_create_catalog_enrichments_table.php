<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI enrichment runs, one row per run (see CatalogEnricher).
     *
     * `trigger` says what started it: an admin, a finished export, or a scan
     * that found new items. `items` holds the supplier items a new-items run
     * enriches; an export run reads the supplier's export instead, and then
     * `source_read_at` is that export's `read_at`, so the panel can tell when
     * the export has been re-scanned since. `import_batch_id` is the review
     * batch the run's result went into.
     */
    public function up(): void
    {
        Schema::create('catalog_enrichments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->string('trigger', 20)->default('manual');
            $table->json('items')->nullable();
            $table->foreignId('import_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('pending')->index();
            $table->string('model', 100)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('process_id')->nullable();
            $table->string('process_host')->nullable();
            $table->unsignedInteger('items_total')->default(0);
            $table->unsignedInteger('items_done')->default(0);
            $table->unsignedInteger('requests_count')->default(0);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('last_run_seconds')->nullable();
            $table->longText('result')->nullable();
            $table->json('check')->nullable();
            $table->json('review_plan')->nullable();
            $table->timestamp('source_read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_enrichments');
    }
};

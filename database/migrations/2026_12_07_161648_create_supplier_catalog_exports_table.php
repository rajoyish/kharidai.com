<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A supplier's catalog export for Admin → Imports: one row per supplier.
     *
     * The request columns (`status`, `full_catalog`, `requested_at`…) describe
     * the latest export asked for. The file columns (`items`,
     * `items_full_catalog`, `unpriced_count`, `read_at`) hold the last scan
     * that succeeded, and are only replaced by another success, so a failed
     * re-export never loses a working file. The download builds the JSON from
     * `items`, so nothing is ever written to disk.
     */
    public function up(): void
    {
        Schema::create('supplier_catalog_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('pending')->index();
            $table->boolean('full_catalog')->default(true);
            $table->string('error', 500)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->json('items')->nullable();
            $table->boolean('items_full_catalog')->default(true);
            $table->unsignedInteger('unpriced_count')->default(0);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_catalog_exports');
    }
};

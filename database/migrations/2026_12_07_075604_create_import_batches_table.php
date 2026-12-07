<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An import batch is a supplier catalog waiting for review: what is new,
     * what changed and what disappeared. Approving it is the only way imported
     * items reach the catalog. Scans, JSON uploads and forwarded messages all
     * produce one; nothing writes PHP seeders.
     */
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('import_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('supplier_item_key');
            $table->json('payload');
            $table->json('suggested_variant_ids')->nullable();
            $table->string('decision', 20)->nullable();
            $table->foreignId('target_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('target_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->json('pricing_override')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('error')->nullable();
            $table->timestamps();

            $table->index(['import_batch_id', 'status'], 'import_items_batch_status_index');
        });

        Schema::table('supplier_offers', function (Blueprint $table) {
            $table->timestamp('ignored_at')->nullable()->after('last_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_offers', function (Blueprint $table) {
            $table->dropColumn('ignored_at');
        });

        Schema::dropIfExists('import_batch_items');
        Schema::dropIfExists('import_batches');
    }
};

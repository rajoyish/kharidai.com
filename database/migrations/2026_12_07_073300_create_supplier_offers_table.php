<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What each supplier charges for an item, in credits, and whether they have
     * it. Several offers can point at one variant; the variant buys from the
     * cheapest one in stock unless an admin pins another.
     *
     * An offer with no variant is one we have seen but not yet linked to the
     * catalog.
     */
    public function up(): void
    {
        Schema::create('supplier_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('supplier_item_key');
            $table->string('supplier_item_name');
            $table->unsignedBigInteger('cost_credits');
            $table->boolean('in_stock')->default(true);
            $table->unsignedTinyInteger('missing_scan_count')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_changed_at')->nullable();
            $table->timestamps();

            $table->unique(['supplier_id', 'supplier_item_key'], 'supplier_offers_item_unique');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->foreignId('pinned_supplier_offer_id')->nullable()->after('supplier_cost_credits')
                ->constrained('supplier_offers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pinned_supplier_offer_id');
        });

        Schema::dropIfExists('supplier_offers');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock is tracked per variant. The product keeps its own `in_stock` as a
     * manual "force off" switch, and gains `has_variant_in_stock`, kept in step
     * by the variant model, so listings can filter on a column instead of a
     * subquery over every variant.
     */
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->boolean('in_stock')->default(true)->after('price_npr');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('has_variant_in_stock')->default(true)->after('in_stock');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('has_variant_in_stock');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('in_stock');
        });
    }
};

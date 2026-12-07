<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Private connection details for a supplier's bot, encrypted at rest by the
     * model's casts (hence `text`: ciphertext is much longer than the value),
     * and the pricing rule its imported variants are quoted with by default.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->text('telegram_bot_username')->nullable()->after('shop_url');
            $table->text('credentials')->nullable()->after('telegram_bot_username');
            $table->text('scan_recipe')->nullable()->after('credentials');
            $table->boolean('scan_enabled')->default(false)->after('scan_recipe');

            $table->string('default_cost_basis', 20)->default('latest')->after('scan_enabled');
            $table->string('default_profit_mode', 10)->default('margin')->after('default_cost_basis');
            $table->decimal('default_target_profit_npr', 12, 2)->nullable()->after('default_profit_mode');
            $table->decimal('default_target_margin_percent', 5, 2)->nullable()->after('default_target_profit_npr');
            $table->string('default_rounding', 20)->default('nearest_10')->after('default_target_margin_percent');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn([
                'telegram_bot_username',
                'credentials',
                'scan_recipe',
                'scan_enabled',
                'default_cost_basis',
                'default_profit_mode',
                'default_target_profit_npr',
                'default_target_margin_percent',
                'default_rounding',
            ]);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The wallet balance the supplier's own bot last showed, from a wallet
     * message the admin forwarded, to check the ledger against. It never
     * changes the ledger.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedBigInteger('bot_wallet_credits')->nullable()->after('default_rounding');
            $table->timestamp('bot_wallet_synced_at')->nullable()->after('bot_wallet_credits');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['bot_wallet_credits', 'bot_wallet_synced_at']);
        });
    }
};

<?php

namespace App\Services\Procurement;

use App\Casts\WalletCredits;
use App\Models\Supplier;

/**
 * Checks the ledger against the wallet balance the supplier's own bot shows.
 *
 * The admin buys from a separate Telegram account that is never automated,
 * so the balance arrives as a wallet message forwarded to the admin bot. It
 * is only ever compared: top-ups and purchases entered by hand stay the
 * ledger's only entries, so every credit keeps its true NPR cost.
 */
class BotWalletCheck
{
    public function __construct(private readonly WalletLedger $ledger) {}

    /**
     * Keep the balance the bot showed and compare it with the ledger.
     *
     * @return array{bot_units: int, ledger_units: int, difference_units: int}
     */
    public function record(Supplier $supplier, string $botCredits): array
    {
        $supplier->forceFill([
            'bot_wallet_credits' => $botCredits,
            'bot_wallet_synced_at' => now(),
        ])->save();

        return $this->compare($supplier);
    }

    /**
     * The last balance the bot showed against the ledger as it stands now, or
     * null before any wallet message was forwarded. A positive difference is
     * credits the bot has that the ledger lacks (a top-up not entered yet); a
     * negative one is spending the ledger has not recorded.
     *
     * @return array{bot_units: int, ledger_units: int, difference_units: int}|null
     */
    public function compare(Supplier $supplier): ?array
    {
        if ($supplier->bot_wallet_credits === null) {
            return null;
        }

        $botUnits = WalletCredits::toUnits($supplier->bot_wallet_credits);
        $ledgerUnits = $this->ledger->summary($supplier)['balance_units'];

        return [
            'bot_units' => $botUnits,
            'ledger_units' => $ledgerUnits,
            'difference_units' => $botUnits - $ledgerUnits,
        ];
    }
}

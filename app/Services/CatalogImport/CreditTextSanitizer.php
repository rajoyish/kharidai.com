<?php

namespace App\Services\CatalogImport;

/**
 * Replaces cryptocurrency names with "credits" in text brought in from a
 * supplier, so no imported name, description or message ever names a coin.
 *
 * Every supplier price is held as credits in that supplier's wallet. The
 * supplier's own bot may say USDT or TRX; the store never does.
 */
class CreditTextSanitizer
{
    /**
     * Coins and stablecoins, the common misspelling "USTD", the token networks
     * suppliers name next to a price, and the exchanges they pay through.
     */
    private const COIN_PATTERN = '/\b(?:USDT|USTD|USDC|BUSD|TUSD|DAI|BTC|ETH|TRX|TON|BNB|LTC|SOL|XMR|XRP|DOGE|AVAX|MATIC|SHIB|(?:TRC|ERC|BEP)-?20|tethers?|bitcoins?|ethereum|ether|tron|toncoin|litecoin|stablecoins?|blockchain|binance|bybit|okx|kucoin|cryptocurrenc(?:y|ies)|crypto)\b/iu';

    public function clean(string $text): string
    {
        $cleaned = preg_replace(self::COIN_PATTERN, 'credits', $text) ?? $text;

        // "5 USDT credits" would otherwise read "5 credits credits".
        return preg_replace('/\bcredits(?:\s+credits)+\b/iu', 'credits', $cleaned) ?? $cleaned;
    }

    /**
     * Clean every string in a nested array, keys untouched.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public function cleanAll(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_string($value) => $this->clean($value),
            is_array($value) => $this->cleanAll($value),
            default => $value,
        }, $values);
    }
}

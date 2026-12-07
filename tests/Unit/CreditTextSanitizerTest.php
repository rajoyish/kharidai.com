<?php

use App\Services\CatalogImport\CreditTextSanitizer;

it('replaces a coin, network or exchange name with credits', function (string $supplierText, string $storeText) {
    expect((new CreditTextSanitizer)->clean($supplierText))->toBe($storeText);
})->with([
    'misspelt stablecoin' => ['Netflix 2 USTD', 'Netflix 2 credits'],
    'token network' => ['Pay 5 TRC20 or ERC-20', 'Pay 5 credits or credits'],
    'exchange' => ['Binance Pay accepted', 'credits Pay accepted'],
    'generic term' => ['Stablecoin only', 'credits only'],
    'no doubled credits' => ['5 USDT credits', '5 credits'],
]);

it('leaves words that only contain a coin ticker alone', function () {
    expect((new CreditTextSanitizer)->clean('Tonight Solar Ethernet Okay'))->toBe('Tonight Solar Ethernet Okay');
});

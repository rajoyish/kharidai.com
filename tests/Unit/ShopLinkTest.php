<?php

use App\Enums\PurchasePlatform;
use App\Services\Procurement\ShopLink;

it('expands shorthand into a full shop link', function (string $typed, string $saved) {
    expect(ShopLink::normalize($typed))->toBe($saved);
})->with([
    'telegram username' => ['@ExampleShopBot', 'https://t.me/ExampleShopBot'],
    'telegram link without scheme' => ['t.me/ExampleShopBot', 'https://t.me/ExampleShopBot'],
    'whatsapp number' => ['+977 9800000000', 'https://wa.me/9779800000000'],
    'bare website' => ['example.com', 'https://example.com'],
    'website with path' => ['www.example.com/shop', 'https://www.example.com/shop'],
    'full link kept' => ['https://discord.gg/example', 'https://discord.gg/example'],
]);

it('leaves something that is not a link as typed', function () {
    expect(ShopLink::normalize('javascript:alert(1)'))->toBe('javascript:alert(1)')
        ->and(ShopLink::normalize('   '))->toBeNull();
});

it('recognises the platform a link points at', function (string $url, PurchasePlatform $platform) {
    expect(ShopLink::platformFor($url))->toBe($platform);
})->with([
    ['https://t.me/ExampleShopBot', PurchasePlatform::Telegram],
    ['https://wa.me/9779800000000', PurchasePlatform::WhatsApp],
    ['https://discord.gg/example', PurchasePlatform::Discord],
    ['https://www.example.com', PurchasePlatform::Website],
]);

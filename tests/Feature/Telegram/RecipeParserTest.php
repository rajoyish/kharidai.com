<?php

use App\Services\Telegram\Scanner\RecipeParser;

/**
 * @param  array<string, mixed>  $extract
 * @param  list<array<string, mixed>>  $messages
 * @return list<array{key: string, name: string, cost_credits: string, in_stock: bool}>
 */
function parseMessages(array $extract, array $messages, array $recipe = []): array
{
    return app(RecipeParser::class)->parse([...$recipe, 'extract' => $extract], $messages);
}

it('reads one item per matching line and skips the rest', function () {
    $items = parseMessages(
        ['pattern' => '^(?<name>.+?)\s+-\s+(?<price>[\d.,]+)', 'out_of_stock' => 'sold out'],
        [['text' => "Our shop\nNetflix 1 Month - 2.04\nSpotify - 1,5 (sold out)\nContact @support"]],
    );

    expect($items)->toBe([
        ['key' => 'name:netflix 1 month', 'name' => 'Netflix 1 Month', 'cost_credits' => '2.04000000', 'in_stock' => true],
        ['key' => 'name:spotify', 'name' => 'Spotify', 'cost_credits' => '1.50000000', 'in_stock' => false],
    ]);
});

it('converts the bot price to credits and removes coin names', function () {
    $items = parseMessages(
        ['pattern' => '^(?<name>.+?):\s*(?<price>[\d.,]+)'],
        [['text' => 'Canva Pro USDT: 1,299.50']],
        ['credits_per_unit' => '0.01'],
    );

    expect($items[0]['name'])->toBe('Canva Pro credits')
        ->and($items[0]['cost_credits'])->toBe('12.99500000');
});

it('keys items by the button that opened them when asked', function () {
    $items = parseMessages(
        ['scope' => 'message', 'pattern' => 'Price:\s*(?<price>[\d.]+)', 'key' => 'button'],
        [['text' => "Netflix\nPrice: 3", 'source_button' => ['text' => 'Netflix', 'data' => 'cHJvZHVjdDo0Mg==']]],
    );

    expect($items)->toBe([['key' => 'btn:cHJvZHVjdDo0Mg==', 'name' => 'Netflix', 'cost_credits' => '3.00000000', 'in_stock' => true]]);
});

it('ignores malformed messages and zero prices', function () {
    expect(parseMessages(['pattern' => '^(?<name>.+) (?<price>[\d.]+)$'], [['text' => 'Free 0'], 'junk', ['text' => null]]))->toBe([]);
});

it('reads prices from button labels, keyed by the stable part of each button', function () {
    $extract = ['scope' => 'buttons', 'pattern' => '^(?<name>.+?)\s+—\s+(?<price>[\d.]+)\s*USDT$', 'key' => 'button', 'key_pattern' => '^product:view:(\w+):'];
    $listing = fn (string $page): array => ['text' => 'Available Products', 'buttons' => [
        [['text' => 'Chatgpt 30D plus — 2 USDT', 'data' => base64_encode("product:view:abc123:{$page}")]],
        [['text' => 'Next ➡️', 'data' => base64_encode('products:page:1')]],
    ]];

    $onFirstPage = parseMessages($extract, [$listing('0')]);
    $onSecondPage = parseMessages($extract, [$listing('1')]);

    expect($onFirstPage)->toBe([['key' => 'btn:abc123', 'name' => 'Chatgpt 30D plus', 'cost_credits' => '2.00000000', 'in_stock' => true]])
        ->and($onSecondPage)->toBe($onFirstPage);
});

it('refuses a recipe with an unknown scope or a broken key pattern', function () {
    expect(app(RecipeParser::class)->errors(['extract' => ['scope' => 'everything', 'pattern' => '(?<price>\d+)', 'key_pattern' => '(']]))
        ->toBe(['"extract.scope" must be "line", "message" or "buttons".', '"extract.key_pattern" is not a valid regular expression.']);
});

it('reads a sold-out line without a price, and skips any other priceless line', function () {
    $items = parseMessages(
        ['pattern' => '^(?:❌\s*)?(?<name>.+?)\s+—\s+(?:(?<price>[\d.]+)\s*USDT|Out of stock|Ask us)$', 'out_of_stock' => 'Out of stock'],
        [['text' => "Netflix — 2 USDT\n❌ Spotify — Out of stock\nCanva — Ask us"]],
    );

    expect($items)->toBe([
        ['key' => 'name:netflix', 'name' => 'Netflix', 'cost_credits' => '2.00000000', 'in_stock' => true],
        ['key' => 'name:spotify', 'name' => 'Spotify', 'cost_credits' => null, 'in_stock' => false],
    ]);
});

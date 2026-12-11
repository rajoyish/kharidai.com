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
    $extract = ['scope' => 'buttons', 'pattern' => '^(?<name>.+?)\s+—\s+(?<price>[\d.]+)\s*pts$', 'key' => 'button', 'key_pattern' => '^item:(\w+):'];
    $listing = fn (string $page): array => ['text' => 'Price list', 'buttons' => [
        [['text' => 'Chatgpt 30D plus — 2 pts', 'data' => base64_encode("item:abc123:{$page}")]],
        [['text' => 'More', 'data' => base64_encode('list:1')]],
    ]];

    $onFirstPage = parseMessages($extract, [$listing('0')]);
    $onSecondPage = parseMessages($extract, [$listing('1')]);

    expect($onFirstPage)->toBe([['key' => 'btn:abc123', 'name' => 'Chatgpt 30D plus', 'cost_credits' => '2.00000000', 'in_stock' => true]])
        ->and($onSecondPage)->toBe($onFirstPage);
});

it('puts the menu that opened a listing in front of names that lack it, when asked', function () {
    $extract = ['scope' => 'buttons', 'pattern' => '^(?<name>.+?)\s+-\s+(?<price>[\d.]+)\s*\$$', 'key' => 'button', 'key_pattern' => '^prod:(\w+)$', 'name_prefix' => 'source'];
    $listing = fn (string $brand, array $buttons): array => [
        'text' => 'Choose a card',
        'source_button' => ['text' => $brand, 'data' => base64_encode("brand:{$brand}")],
        'buttons' => array_map(fn (array $button): array => [['text' => $button[0], 'data' => base64_encode("prod:{$button[1]}")]], $buttons),
    ];

    $items = parseMessages($extract, [
        $listing('Example Cards (12)', [['USA 50 Usd - 47.94 $', 'a1']]),
        $listing('Other Cards', [['USA 50 Usd - 52.89 $', 'b1'], ['Other Cards Gold - 3 $', 'b2']]),
        ['text' => 'No menu opened this', 'buttons' => [[['text' => 'Loose Item - 1 $', 'data' => base64_encode('prod:c1')]]]],
    ]);

    expect(array_column($items, 'name', 'key'))->toBe([
        'btn:a1' => 'Example Cards · USA 50 Usd',
        'btn:b1' => 'Other Cards · USA 50 Usd',
        'btn:b2' => 'Other Cards Gold',
        'btn:c1' => 'Loose Item',
    ]);
});

it('refuses a name prefix other than the source menu, or without button keys', function () {
    $parser = app(RecipeParser::class);

    expect($parser->errors(['extract' => ['pattern' => '(?<price>\d+)', 'key' => 'button', 'name_prefix' => 'path']]))
        ->toBe(['"extract.name_prefix" must be "source".'])
        ->and($parser->errors(['extract' => ['pattern' => '(?<price>\d+)', 'name_prefix' => 'source']]))
        ->toBe(['"extract.name_prefix" needs "extract.key": "button".']);
});

it('refuses a recipe with an unknown scope or a broken key pattern', function () {
    expect(app(RecipeParser::class)->errors(['extract' => ['scope' => 'everything', 'pattern' => '(?<price>\d+)', 'key_pattern' => '(']]))
        ->toBe(['"extract.scope" must be "line", "message" or "buttons".', '"extract.key_pattern" is not a valid regular expression.']);
});

it('reads a sold-out line without a price, and skips any other priceless line', function () {
    $items = parseMessages(
        ['pattern' => '^(?:❌\s*)?(?<name>.+?)\s+—\s+(?:(?<price>[\d.]+)\s*pts|Out of stock|Ask us)$', 'out_of_stock' => 'Out of stock'],
        [['text' => "Netflix — 2 pts\n❌ Spotify — Out of stock\nCanva — Ask us"]],
    );

    expect($items)->toBe([
        ['key' => 'name:netflix', 'name' => 'Netflix', 'cost_credits' => '2.00000000', 'in_stock' => true],
        ['key' => 'name:spotify', 'name' => 'Spotify', 'cost_credits' => null, 'in_stock' => false],
    ]);
});

it('reads product pages into their items without taking prices from them', function () {
    $recipe = [
        'details' => ['button' => '.', 'pattern' => '^(?<name>[^\n]+).*?━+\s*(?<description>.+?)\s*(?:💬|$)'],
        'extract' => ['pattern' => '^(?<name>.+?)\s+-\s+(?<price>[\d.]+)$'],
    ];
    $messages = [
        ['text' => "Adobe Express 12… - 0.2\nCanva Pro - 1"],
        ['details' => true, 'source_button' => ['text' => 'Adobe Express 12… - 0.2', 'data' => null], 'text' => "Adobe Express 12 Month\n━━━━\nNo payment method needed.\n  Pay with USDT - 9\n\n\n\nRedeem on your account.\n💬 Support"],
    ];
    $parser = app(RecipeParser::class);

    $items = $parser->withDetails($recipe, $parser->parse($recipe, $messages), $messages);

    expect($items)->toHaveCount(2)
        ->and($items[0])->toMatchArray([
            'key' => 'name:adobe express 12…',
            'cost_credits' => '0.20000000',
            'supplier_title' => 'Adobe Express 12 Month',
            'supplier_description' => "No payment method needed.\nPay with credits - 9\n\nRedeem on your account.",
        ])
        ->and($items[1])->toMatchArray(['key' => 'name:canva pro', 'supplier_title' => null, 'supplier_description' => null]);
});

it('keeps a whole product page when the recipe has no details pattern', function () {
    $recipe = ['details' => ['button' => '.'], 'extract' => ['scope' => 'buttons', 'pattern' => '^(?<name>.+) — (?<price>[\d.]+)$', 'key' => 'button']];
    $button = ['text' => 'Netflix — 2', 'data' => 'cHJvZDox'];
    $messages = [
        ['text' => 'Shop', 'buttons' => [[$button]]],
        ['details' => true, 'source_button' => $button, 'text' => "Netflix\n\nWorks on TV."],
    ];
    $parser = app(RecipeParser::class);

    expect($parser->withDetails($recipe, $parser->parse($recipe, $messages), $messages)[0])
        ->toMatchArray(['supplier_title' => null, 'supplier_description' => "Netflix\n\nWorks on TV."]);
});

it('refuses details without a button or with a broken pattern', function () {
    $extract = ['pattern' => '(?<price>\d+)'];

    expect(app(RecipeParser::class)->errors(['details' => ['back' => 'Back'], 'extract' => $extract]))
        ->toBe(['"details" needs "button": the product buttons to open.'])
        ->and(app(RecipeParser::class)->errors(['details' => ['button' => '.', 'pattern' => '('], 'extract' => $extract]))
        ->toBe(['"details.pattern" is not a valid regular expression.']);
});

it('reads a wallet balance with the default pattern, in credits', function () {
    $parser = app(RecipeParser::class);
    $recipe = ['extract' => ['pattern' => '(?<price>\d+)'], 'credits_per_unit' => '2'];

    expect($parser->walletBalance($recipe, "💳 Wallet\n💰 Available balance: 0.18$"))->toBe('0.36000000')
        ->and($parser->walletBalance($recipe, 'Current Balance: 1,250.50 USDT'))->toBe('2501.00000000')
        ->and($parser->walletBalance($recipe, 'Netflix - 2.50'))->toBeNull();
});

it('reads a wallet balance with the recipe\'s own pattern', function () {
    $recipe = ['extract' => ['pattern' => '(?<price>\d+)'], 'wallet' => ['pattern' => 'Credits left:\s*(?<balance>[\d.]+)']];

    expect(app(RecipeParser::class)->walletBalance($recipe, 'Credits left: 4.5'))->toBe('4.50000000');
});

it('refuses a wallet pattern without a balance group', function () {
    expect(app(RecipeParser::class)->errors(['extract' => ['pattern' => '(?<price>\d+)'], 'wallet' => ['pattern' => 'Balance: ([\d.]+)']]))
        ->toBe(['"wallet.pattern" needs a (?<balance>...) group.']);
});

it('accepts nested items, callback data filters, style skips and pagination', function () {
    $recipe = [
        'steps' => [['send' => '/start'], ['click' => '^Products$']],
        'pages' => ['next' => '^Next', 'max' => 10],
        'items' => [
            'button' => '.',
            'data' => '^cat:',
            'skip_styles' => ['danger'],
            'back' => '^Categories$',
            'max' => 200,
            'pages' => ['next' => '^Next', 'max' => 5],
            'items' => [
                'button' => '.',
                'data' => '^sub:',
                'skip_styles' => ['danger'],
                'back' => '^Back$',
                'max' => 50,
            ],
        ],
        'extract' => [
            'scope' => 'buttons',
            'pattern' => '^(?<name>.+?)\s+-\s+(?<price>\d+(?:\.\d+)?)\$$',
            'key' => 'button',
            'key_pattern' => '^prod:(\w+)$',
        ],
        'details' => [
            'button' => '\$$',
            'data' => '^prod:',
            'back' => '^Back$',
        ],
    ];

    expect(app(RecipeParser::class)->errors($recipe))->toBe([]);
});

it('refuses invalid pagination, data filters, skip styles and nested item openers', function (array $overrides, string $expectedError) {
    $recipe = ['extract' => ['pattern' => '(?<price>\d+)'], ...$overrides];

    expect(app(RecipeParser::class)->errors($recipe))->toContain($expectedError);
})->with([
    'pages missing next' => [['pages' => ['max' => 5]], '"pages" needs "next": the button that opens the next page.'],
    'pages broken next regex' => [['pages' => ['next' => '(']], '"pages.next" is not a valid regular expression.'],
    'pages non-positive max' => [['pages' => ['next' => 'Next', 'max' => 0]], '"pages.max" must be a positive integer.'],
    'items missing button' => [['items' => ['data' => '^cat:']], '"items" needs "button": the buttons to open.'],
    'items broken data regex' => [['items' => ['button' => '.', 'data' => '(']], '"items.data" is not a valid regular expression.'],
    'items unknown skip_styles' => [['items' => ['button' => '.', 'skip_styles' => ['warning']]], '"items.skip_styles" must list "danger", "primary" or "success".'],
    'nested items broken back regex' => [['items' => ['button' => '.', 'items' => ['button' => '.', 'back' => '(']]], '"items.items.back" is not a valid regular expression.'],
    'details broken data regex' => [['details' => ['button' => '.', 'data' => '(']], '"details.data" is not a valid regular expression.'],
]);

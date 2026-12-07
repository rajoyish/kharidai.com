<?php

use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Events\VariantOffersExhausted;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Services\Telegram\AdminBot\AdminNotifier;
use App\Services\Telegram\AdminBot\BotReply;
use App\Services\Telegram\AdminBot\CallbackStore;
use App\Services\Telegram\AdminBot\CatalogAlerts;
use App\Services\Telegram\BotApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const ADMIN_TELEGRAM_ID = 111;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    config([
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => ADMIN_TELEGRAM_ID,
        'telegram.admin.website_user_id' => $this->admin->id,
    ]);
    Http::fake([
        '*/setMyCommands' => Http::response(['ok' => true, 'result' => true]),
        '*/setChatMenuButton' => Http::response(['ok' => true, 'result' => true]),
        '*' => Http::response(['ok' => true, 'result' => []]),
    ]);
});

/**
 * @param  array<string, mixed>  $message
 */
function botMessage(array $message, int $fromId = ADMIN_TELEGRAM_ID): array
{
    return ['update_id' => 1, 'message' => ['message_id' => 5, 'from' => ['id' => $fromId], 'chat' => ['id' => $fromId, 'type' => 'private'], ...$message]];
}

function botButton(string $callbackData, int $fromId = ADMIN_TELEGRAM_ID): array
{
    return ['update_id' => 2, 'callback_query' => ['id' => 'cb', 'data' => $callbackData, 'from' => ['id' => $fromId], 'message' => ['message_id' => 5, 'chat' => ['id' => $fromId, 'type' => 'private']]]];
}

/**
 * @return list<string>
 */
function sentTexts(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/sendMessage'))
        ->map(fn (array $pair): string => (string) $pair[0]['text'])
        ->values()
        ->all();
}

it('answers the admin through the webhook', function () {
    Product::factory()->create(['title' => 'Netflix Premium']);

    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => '/find netflix']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === ADMIN_TELEGRAM_ID);
});

it('silently ignores updates that are not from the admin\'s private chat', function (string $pathToken, string $secret, array $update) {
    $this->postJson(route('telegram.webhook', $pathToken), $update, ['X-Telegram-Bot-Api-Secret-Token' => $secret])
        ->assertOk()
        ->assertContent('');

    Http::assertNothingSent();
})->with([
    'wrong path token' => ['wrong', 'hook-secret', botMessage(['text' => '/batches'])],
    'wrong secret header' => ['path-token', 'wrong', botMessage(['text' => '/batches'])],
    'another user' => ['path-token', 'hook-secret', botMessage(['text' => '/menu'], 999)],
    'a group chat' => ['path-token', 'hook-secret', ['update_id' => 3, 'message' => ['from' => ['id' => ADMIN_TELEGRAM_ID], 'chat' => ['id' => -5, 'type' => 'group'], 'text' => '/menu']]],
    'another private chat' => ['path-token', 'hook-secret', ['update_id' => 4, 'message' => ['from' => ['id' => ADMIN_TELEGRAM_ID], 'chat' => ['id' => 999, 'type' => 'private'], 'text' => '/menu']]],
]);

it('ignores every update while the bot is switched off', function () {
    config(['telegram.bot.enabled' => false]);

    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => '/batches']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();

    Http::assertNothingSent();
});

it('stops answering when the linked website account loses admin rights', function () {
    $this->admin->forceFill(['is_admin' => false])->save();

    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => '/batches']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();

    Http::assertNothingSent();
});

it('runs a button once and refuses it the second time', function () {
    $variant = ProductVariant::factory()->create(['in_stock' => true]);
    $callback = app(CallbackStore::class)->button('Out of stock', 'variant.toggle_stock', ['id' => $variant->id])['callback_data'];
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), $headers)->assertOk();
    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), $headers)->assertOk();

    expect($variant->refresh()->in_stock)->toBeFalse()
        ->and(sentTexts()[1])->toBe('That button has expired. Open the item again.');
});

it('asks before a button marked for confirmation acts', function () {
    $batch = ImportBatch::factory()->create();
    $callback = app(CallbackStore::class)->button('Reject', 'batch.reject', ['id' => $batch->id], 'Reject batch?')['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);

    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Pending)
        ->and(sentTexts())->toBe(['Reject batch?']);
});

it('approves the decided items of a batch from the bot', function () {
    $variant = ProductVariant::factory()->create();
    $offer = SupplierOffer::factory()->create(['product_variant_id' => $variant->id, 'supplier_item_name' => 'Old']);
    $item = ImportBatchItem::factory()->for(ImportBatch::factory()->for($offer->supplier), 'batch')->create([
        'kind' => 'changed',
        'supplier_item_key' => $offer->supplier_item_key,
        'decision' => ImportItemDecision::Apply,
        'payload' => ['name' => 'Renamed', 'cost_credits' => '1.00000000', 'in_stock' => true],
    ]);
    $callback = app(CallbackStore::class)->button('Approve', 'batch.approve', ['id' => $item->import_batch_id])['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);

    expect($offer->refresh()->supplier_item_name)->toBe('Renamed')
        ->and($item->batch->refresh()->status)->toBe(ImportBatchStatus::Applied);
});

it('reads prices from a message forwarded from a supplier bot', function () {
    $supplier = Supplier::factory()->create([
        'telegram_bot_username' => '@example_shop_bot',
        'scan_recipe' => ['extract' => ['pattern' => '^(?<name>.+?) - (?<price>[\d.]+)']],
    ]);
    $variant = ProductVariant::factory()->create();
    $offer = SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $variant->id, 'supplier_item_key' => 'name:netflix', 'supplier_item_name' => 'Netflix', 'cost_credits' => '2']);

    $this->postJson(route('telegram.webhook', 'path-token'), botMessage([
        'text' => "Netflix - 3\nUnknown Item - 1",
        'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 42, 'is_bot' => true, 'username' => 'Example_Shop_Bot']],
    ]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);

    expect($offer->refresh()->cost_credits)->toBe('3.00000000')
        ->and($offer->missing_scan_count)->toBe(0)
        ->and(ImportBatch::query()->sole()->items()->count())->toBe(1);
});

it('refuses a forwarded message from a bot that is not a supplier', function () {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage([
        'text' => 'Netflix - 3',
        'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 42, 'is_bot' => true, 'username' => 'random_bot']],
    ]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);

    expect(sentTexts())->toBe(['@random_bot is not a supplier bot. Add it to a supplier\'s automation settings first.']);
});

it('holds back a repeated alert within the window', function () {
    $notifier = app(AdminNotifier::class);

    expect($notifier->send(BotReply::text('First'), 'same-problem'))->toBeTrue()
        ->and($notifier->send(BotReply::text('Again'), 'same-problem'))->toBeFalse()
        ->and($notifier->send(BotReply::text('Other'), 'other-problem'))->toBeTrue();
});

it('alerts the admin when a variant runs out of suppliers', function () {
    $variant = ProductVariant::factory()->create();

    app(CatalogAlerts::class)->offersExhausted(new VariantOffersExhausted($variant));

    expect(sentTexts())->toHaveCount(1);
});

it('registers the webhook without printing its secret path', function () {
    $this->artisan('telegram:set-webhook')
        ->doesntExpectOutputToContain('path-token')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/setWebhook')
        && $request['secret_token'] === 'hook-secret'
        && str_ends_with((string) $request['url'], '/telegram/webhook/path-token'));
});

it('registers commands and the menu button for the admin private chat only', function () {
    $this->artisan('telegram:set-menu')->assertSuccessful();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/setMyCommands')
        && $request['scope'] === ['type' => 'chat', 'chat_id' => ADMIN_TELEGRAM_ID]
        && array_column($request['commands'], 'command') === ['menu', 'products', 'find', 'batches', 'scanner', 'product', 'variant', 'cancel']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/setChatMenuButton')
        && $request['chat_id'] === ADMIN_TELEGRAM_ID
        && $request['menu_button'] === ['type' => 'commands']);
});

it('refuses to register the menu after the website user loses admin rights', function () {
    $this->admin->forceFill(['is_admin' => false])->save();

    $this->artisan('telegram:set-menu')->assertFailed();

    Http::assertNothingSent();
});

it('opens the menu and lets the admin search or navigate with buttons', function () {
    Product::factory()->create(['title' => 'Netflix Premium']);
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/menu']), $headers)->assertOk();

    expect(sentTexts())->toBe(['<b>Kharidai Admin</b>']);
    $menu = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))->first()[0];
    [$browse, $search, $batches, $scanner] = array_merge(...$menu['reply_markup']['inline_keyboard']);
    expect([$browse['text'], $search['text'], $batches['text'], $scanner['text']])->toBe(['Browse products', 'Find products', 'Import batches', 'Scanner status']);
    expect([$browse['style'], $batches['style']])->toBe(['primary', 'success']);

    $this->postJson($webhook, botButton($search['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botMessage(['text' => 'Netflix']), $headers)->assertOk();
    $this->postJson($webhook, botButton($batches['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botButton($scanner['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botButton($browse['callback_data']), $headers)->assertOk();

    expect(sentTexts()[2])->toBe('Products matching <b>Netflix</b>:');
    expect(sentTexts()[3])->toContain('batches');
    expect(sentTexts()[4])->toContain('Supplier scanner');
    expect(sentTexts()[5])->toBe('<b>Available products</b> · Page 1');
});

it('lists storefront-available products alphabetically and opens them by button', function () {
    Product::factory()->create(['title' => 'Zen Music']);
    Product::factory()->create(['title' => 'Atlas Design']);
    Product::factory()->hidden()->create(['title' => 'Hidden draft']);
    Product::factory()->create(['title' => 'Switched off', 'in_stock' => false]);
    ProductVariant::factory()->outOfStock()->for(Product::factory()->state(['title' => 'Sold out']))->create();
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/products']), $headers)->assertOk();

    $reply = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))->sole()[0];
    $buttons = array_merge(...$reply['reply_markup']['inline_keyboard']);
    expect(array_column($buttons, 'text'))->toBe(['Atlas Design', 'Zen Music']);

    $this->postJson($webhook, botButton($buttons[0]['callback_data']), $headers)->assertOk();

    expect(sentTexts()[1])->toContain('<b>Atlas Design</b>');
});

it('lets the admin page through more than ten available products', function () {
    Product::factory()->count(11)->sequence(fn ($sequence): array => ['title' => sprintf('Product %02d', $sequence->index + 1)])->create();
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/products']), $headers)->assertOk();

    $replies = fn () => Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'));
    $firstPage = array_merge(...$replies()->last()[0]['reply_markup']['inline_keyboard']);
    expect($firstPage)->toHaveCount(11);
    expect($firstPage[10]['text'])->toBe('Next');

    $this->postJson($webhook, botButton($firstPage[10]['callback_data']), $headers)->assertOk();

    $secondPage = array_merge(...$replies()->last()[0]['reply_markup']['inline_keyboard']);
    expect(array_column($secondPage, 'text'))->toBe(['Product 11', 'Previous']);

    $this->postJson($webhook, botButton($secondPage[1]['callback_data']), $headers)->assertOk();

    expect(sentTexts()[2])->toBe('<b>Available products</b> · Page 1');
});

it('explains when no products are available', function () {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => '/products']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    expect(sentTexts())->toBe(['No products are currently available.']);
});

it('installs a persistent menu launcher with the Kharidai wordmark', function () {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => '/start']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    Http::assertSent(function (Request $request): bool {
        if (! str_ends_with($request->url(), '/sendPhoto') || ! $request->hasFile('photo', null, 'kharidai.png')) {
            return false;
        }

        $parts = array_column($request->data(), 'contents', 'name');

        return (int) $parts['chat_id'] === ADMIN_TELEGRAM_ID
            && json_decode($parts['reply_markup'], true) === [
                'keyboard' => [[['text' => 'Open admin menu', 'style' => 'success']]],
                'resize_keyboard' => true,
                'is_persistent' => true,
            ];
    });
});

it('opens the inline menu again from the persistent launcher without reinstalling it', function () {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => 'Open admin menu']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    Http::assertSentCount(1);
    expect(sentTexts())->toBe(['<b>Kharidai Admin</b>']);
});

it('prompts for a name when Find is picked from the Telegram command list', function () {
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/find']), $headers)->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['text'] === 'Send part of a product name. Send /cancel to stop.'
        && $request['reply_markup'] === ['force_reply' => true]);
});

it('leaves out link buttons Telegram cannot open, and keeps the rest of the message', function () {
    app(BotApi::class)->sendMessage(ADMIN_TELEGRAM_ID, 'Netflix', [
        [['text' => 'Hide', 'callback_data' => 'x'], ['text' => 'Local', 'url' => 'http://localhost:8000/admin']],
        [['text' => 'Site', 'url' => 'http://kharidai-com.test/admin']],
        [['text' => 'LAN', 'url' => 'http://192.168.1.5/admin']],
        [['text' => 'Live', 'url' => 'https://kharidai.com/admin']],
    ]);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['reply_markup']['inline_keyboard'] === [
            [['text' => 'Hide', 'callback_data' => 'x']],
            [['text' => 'Live', 'url' => 'https://kharidai.com/admin']],
        ]);
});

it('keeps paragraphs apart when previewing a product description', function () {
    $product = Product::factory()->create(['description' => '<p>First paragraph.</p><p>Second &amp; last.</p>']);

    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => "/product {$product->id}"]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    expect(implode("\n", sentTexts()))->toContain('First paragraph. Second &amp; last.');
});

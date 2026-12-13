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
use App\Models\WalletTopUp;
use App\Services\Telegram\AdminBot\AdminNotifier;
use App\Services\Telegram\AdminBot\BotReply;
use App\Services\Telegram\AdminBot\CallbackStore;
use App\Services\Telegram\AdminBot\CatalogAlerts;
use App\Services\Telegram\BotApi;
use Illuminate\Http\Client\Factory as HttpFactory;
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
 * The text of every message the bot sent or redrew in place.
 *
 * @return list<string>
 */
function sentTexts(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/sendMessage') || str_ends_with($pair[0]->url(), '/editMessageText'))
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
        ->and(sentTexts())->toHaveCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
        && ($request->data()['text'] ?? null) === '⌛ That button has expired. Open the item again.'
        && ($request->data()['show_alert'] ?? null) === true);
});

it('redraws the pressed message instead of sending a new one', function () {
    $variant = ProductVariant::factory()->create(['in_stock' => true]);
    $callback = app(CallbackStore::class)->button('Open', 'variant.show', ['id' => $variant->id])['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/editMessageText')
        && $request['message_id'] === 5
        && str_contains((string) $request['text'], e($variant->name)));
});

it('sends a new message when the pressed one can no longer be edited', function () {
    Http::swap(new HttpFactory);
    Http::fake([
        '*/editMessageText' => Http::response(['ok' => false, 'description' => 'message is not modified'], 400),
        '*' => Http::response(['ok' => true, 'result' => []]),
    ]);
    $callback = app(CallbackStore::class)->button('Batches', 'batch.index')['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['text'] === '✨ No import batches are waiting for review.');
});

it('goes back to the item when a confirmation is declined', function () {
    $product = Product::factory()->create(['title' => 'Netflix Premium', 'is_visible' => true]);
    $callback = app(CallbackStore::class)->button('Hide', 'product.toggle_visible', ['id' => $product->id], 'Hide it?')['callback_data'];
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botButton($callback), $headers)->assertOk();
    $confirmation = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/editMessageText'))->sole()[0];
    [$yes, $no] = $confirmation['reply_markup']['inline_keyboard'][0];
    expect([$yes['text'], $no['text']])->toBe(['✅ Yes', '✖️ No']);

    $this->postJson($webhook, botButton($no['callback_data']), $headers)->assertOk();

    expect($product->refresh()->is_visible)->toBeTrue()
        ->and(sentTexts()[1])->toContain('<b>Netflix Premium</b>');
});

it('keeps an ignored alert but takes its buttons away', function () {
    $callback = app(CallbackStore::class)->button('🙈 Ignore', 'alert.ignore')['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();

    expect(sentTexts())->toBe([]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/editMessageReplyMarkup')
        && $request['reply_markup'] === ['inline_keyboard' => []]);
});

it('asks before a button marked for confirmation acts', function () {
    $batch = ImportBatch::factory()->create();
    $callback = app(CallbackStore::class)->button('Reject', 'batch.reject', ['id' => $batch->id], 'Reject batch?')['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);

    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Pending)
        ->and(sentTexts())->toBe(['❓ Reject batch?']);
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

/**
 * A verified supplier whose ledger holds 1.39 credits, and its forwarded wallet message.
 *
 * @return array{0: Supplier, 1: WalletTopUp}
 */
function walletSupplier(bool $isVerified = true): array
{
    $supplier = Supplier::factory()->create([
        'is_verified' => $isVerified,
        'telegram_bot_username' => '@example_shop_bot',
        'scan_recipe' => ['extract' => ['scope' => 'buttons', 'pattern' => '^(?<name>.+?) - (?<price>[\d.]+)\$$']],
    ]);
    $topUp = WalletTopUp::factory()->for($supplier)->create(['credits_received' => '1.39', 'credits_remaining' => '1.39']);

    return [$supplier, $topUp];
}

function forwardWallet(string $text): void
{
    test()->postJson(route('telegram.webhook', 'path-token'), botMessage([
        'text' => $text,
        'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 42, 'is_bot' => true, 'username' => 'example_shop_bot']],
    ]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);
}

it('records a forwarded wallet balance and says how far the ledger is off, without changing it', function () {
    [$supplier, $topUp] = walletSupplier();

    forwardWallet("💳 Wallet\n\n💰 Available balance: 0.18$\n\nRecent activity\n- 1.21$ — Purchase (EX-123)");

    $supplier->refresh();
    expect($supplier->bot_wallet_credits)->toBe('0.18000000')
        ->and($supplier->bot_wallet_synced_at)->not->toBeNull()
        ->and($topUp->refresh()->credits_remaining)->toBe('1.39000000')
        ->and(sentTexts())->toBe(['⚠️ <b>'.e($supplier->name).'</b> wallet synced: the bot shows 0.18 credits but the ledger has 1.39. The bot has 1.21 less: spending the ledger has not recorded yet. Add the missing purchases on the supplier page.']);
});

it('confirms a forwarded wallet balance that matches the ledger', function () {
    [$supplier] = walletSupplier();

    forwardWallet("💰 Your Wallet\n\nCurrent Balance: 1.39 USDT");

    expect(sentTexts())->toBe(['✅ <b>'.e($supplier->name).'</b> wallet synced: the bot shows 1.39 credits, the same as the ledger.']);
});

it('does not record the wallet of a supplier that is not verified', function () {
    [$supplier] = walletSupplier(isVerified: false);

    forwardWallet('Available balance: 0.18$');

    expect($supplier->refresh()->bot_wallet_credits)->toBeNull()
        ->and(sentTexts()[0])->toContain('is not a verified supplier');
});

const RECEIPT = "✅ Purchase Successful!\n\n🧾 Order Summary:\n🛍️ Product: Example Plan 30D\n📦 Quantity: 1\n💰 Total Paid: 1.2 USDT\n\n🔑 Your items:\n1. secret-key\n\n💰 Remaining Balance: 0.19 USDT";

function forwardReceipt(string $text = RECEIPT, int $sentAt = 1_765_000_000): void
{
    test()->postJson(route('telegram.webhook', 'path-token'), botMessage([
        'text' => $text,
        'forward_origin' => ['type' => 'user', 'date' => $sentAt, 'sender_user' => ['id' => 42, 'is_bot' => true, 'username' => 'example_shop_bot']],
    ]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);
}

it('records a forwarded purchase receipt in the ledger and then syncs the wallet', function () {
    [$supplier, $topUp] = walletSupplier();
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $variant->id, 'supplier_item_name' => 'example plan 30d']);

    forwardReceipt();

    $purchase = $supplier->purchases()->sole();
    expect($purchase->description)->toBe('Example Plan 30D')
        ->and($purchase->quantity)->toBe(1)
        ->and($purchase->credits_spent)->toBe('1.20000000')
        ->and($purchase->product_variant_id)->toBe($variant->id)
        ->and($purchase->user_id)->toBe($this->admin->id)
        ->and($purchase->purchased_at->timestamp)->toBe(1_765_000_000)
        ->and($purchase->notes)->not->toContain('secret-key')
        ->and($topUp->refresh()->credits_remaining)->toBe('0.19000000')
        ->and(sentTexts()[0])->toContain('recorded 1 × Example Plan 30D for 1.2 credits')
        ->and(sentTexts()[0])->toContain('wallet synced: the bot shows 0.19 credits, the same as the ledger.');
});

it('records a forwarded receipt only once', function () {
    [$supplier] = walletSupplier();

    forwardReceipt();
    forwardReceipt();

    expect($supplier->purchases()->count())->toBe(1)
        ->and(sentTexts()[1])->toContain('already in the ledger');
});

it('keeps the exact total when a receipt does not split evenly across its quantity', function () {
    [$supplier] = walletSupplier();

    forwardReceipt("Product: Example Plan\nQuantity: 3\nTotal Paid: 1 USDT");

    $purchase = $supplier->purchases()->sole();
    expect($purchase->credits_spent)->toBe('1.00000000')
        ->and($purchase->quantity)->toBe(1)
        ->and($purchase->description)->toBe('3 × Example Plan');
});

it('does not record a receipt the ledger has too few credits for', function () {
    [$supplier] = walletSupplier();

    forwardReceipt("Product: Example Plan\nQuantity: 1\nTotal Paid: 5 USDT");

    expect($supplier->purchases()->count())->toBe(0)
        ->and(sentTexts()[0])->toContain('was not recorded. Not enough credits.');
});

it('does not record a receipt from a supplier that is not verified', function () {
    [$supplier] = walletSupplier(isVerified: false);

    forwardReceipt();

    expect($supplier->purchases()->count())->toBe(0)
        ->and(sentTexts()[0])->toContain('so the purchase was not recorded');
});

it('reads a receipt with the recipe\'s own purchase pattern', function () {
    [$supplier] = walletSupplier();
    $supplier->forceFill(['scan_recipe' => [...$supplier->scan_recipe, 'purchase' => ['pattern' => 'Bought (?<quantity>\d+) x (?<product>.+?) for (?<total>[\d.]+)']]])->save();

    forwardReceipt('Bought 2 x Example Plan for 0.6');

    $purchase = $supplier->purchases()->sole();
    expect($purchase->quantity)->toBe(2)
        ->and($purchase->unit_cost_credits)->toBe('0.30000000');
});

it('records each new order from a forwarded order list once, by its order number', function () {
    [$supplier, $topUp] = walletSupplier();

    forwardReceipt("📦 My Orders · Latest 1\n\nEX-ABCD1234 — 100\$ API Plan 30days ×1 — 1.02$\nStatus: Delivered", sentAt: 1_765_000_000);
    forwardReceipt("📦 My Orders · Latest 2\n\nEX-WXYZ9876 — Example Plan ×2 — 0.30$\nStatus: Delivered\n\nEX-ABCD1234 — 100\$ API Plan 30days ×1 — 1.02$\nStatus: Delivered", sentAt: 1_765_000_500);

    $purchases = $supplier->purchases()->orderBy('id')->get();
    expect($purchases->pluck('reference')->all())->toBe(['EX-ABCD1234', 'EX-WXYZ9876'])
        ->and($purchases[0]->description)->toBe('100$ API Plan 30days')
        ->and($purchases[0]->credits_spent)->toBe('1.02000000')
        ->and($purchases[1]->quantity)->toBe(2)
        ->and($purchases[1]->unit_cost_credits)->toBe('0.15000000')
        ->and($topUp->refresh()->credits_remaining)->toBe('0.07000000')
        ->and(sentTexts()[1])->toContain('1 purchase(s) already in the ledger were skipped');
});

it('leaves refunded and cancelled orders out of the ledger', function () {
    [$supplier] = walletSupplier();

    forwardReceipt("EX-AAAA1111 — Example Plan ×1 — 0.50$\nStatus: Refunded\n\nEX-BBBB2222 — Example Plan ×1 — 0.40$\nStatus: Cancelled\n\nEX-CCCC3333 — Example Plan ×1 — 0.30$\nStatus: Delivered");

    expect($supplier->purchases()->pluck('reference')->all())->toBe(['EX-CCCC3333']);
});

it('undoes a purchase recorded from a receipt', function () {
    [$supplier, $topUp] = walletSupplier();
    forwardReceipt();
    $callback = app(CallbackStore::class)->button('Undo', 'purchase.undo', ['id' => $supplier->purchases()->sole()->id])['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);

    expect($supplier->purchases()->count())->toBe(0)
        ->and($topUp->refresh()->credits_remaining)->toBe('1.39000000');
});

it('refuses a forwarded message from a bot that is not a supplier', function () {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage([
        'text' => 'Netflix - 3',
        'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 42, 'is_bot' => true, 'username' => 'random_bot']],
    ]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);

    expect(sentTexts())->toBe(['🚫 @random_bot is not a supplier bot. Add it to a supplier\'s automation settings first.']);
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
    ImportBatch::factory()->create();
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/menu']), $headers)->assertOk();

    expect(sentTexts())->toBe(['Tap the button below at any time to reopen the admin menu.', "🏪 <b>Kharidai Admin</b>\n🟢 1 live product · 📥 1 to review"]);
    $menu = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))->values()->get(1)[0];
    [$browse, $search, $batches, $scanner, $help] = array_merge(...$menu['reply_markup']['inline_keyboard']);
    expect([$browse['text'], $search['text'], $batches['text'], $scanner['text'], $help['text']])->toBe(['🛍 Products', '🔎 Find', '📥 Imports (1)', '🛰 Scanner', '❔ Help']);
    expect([$browse['style'], $batches['style']])->toBe(['primary', 'success']);

    $this->postJson($webhook, botButton($search['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botMessage(['text' => 'Netflix']), $headers)->assertOk();
    $this->postJson($webhook, botButton($batches['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botButton($scanner['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botButton($browse['callback_data']), $headers)->assertOk();

    expect(sentTexts()[3])->toStartWith('🔎 <b>1 match</b> for <b>Netflix</b>');
    expect(sentTexts()[4])->toContain('Import batches');
    expect(sentTexts()[5])->toContain('Supplier scanner');
    expect(sentTexts()[6])->toBe('🛍 <b>Available products</b> · page 1');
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
    expect(array_column($buttons, 'text'))->toBe(['Atlas Design', 'Zen Music', '🏠 Menu']);

    $this->postJson($webhook, botButton($buttons[0]['callback_data']), $headers)->assertOk();

    expect(sentTexts()[1])->toContain('<b>Atlas Design</b>');
});

it('lets the admin page through more than ten available products', function () {
    Product::factory()->count(11)->sequence(fn ($sequence): array => ['title' => sprintf('Product %02d', $sequence->index + 1)])->create();
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/products']), $headers)->assertOk();

    $replies = fn () => Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') || str_ends_with($request->url(), '/editMessageText'));
    $firstPage = array_merge(...$replies()->last()[0]['reply_markup']['inline_keyboard']);
    expect($firstPage)->toHaveCount(12);
    expect(array_column(array_slice($firstPage, 10), 'text'))->toBe(['🏠 Menu', 'Next ▶️']);

    $this->postJson($webhook, botButton($firstPage[11]['callback_data']), $headers)->assertOk();

    $secondPage = array_merge(...$replies()->last()[0]['reply_markup']['inline_keyboard']);
    expect(array_column($secondPage, 'text'))->toBe(['Product 11', '◀️ Prev', '🏠 Menu']);

    $this->postJson($webhook, botButton($secondPage[1]['callback_data']), $headers)->assertOk();

    expect(sentTexts()[2])->toBe('🛍 <b>Available products</b> · page 1');
});

it('explains when no products are available', function () {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => '/products']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    expect(sentTexts())->toBe(['🛍 No products are currently available.']);
});

it('installs a persistent menu launcher as plain text, so no image piles up in the chat', function () {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => '/start']), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendPhoto'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['chat_id'] === ADMIN_TELEGRAM_ID
        && $request['text'] === 'Tap the button below at any time to reopen the admin menu.'
        && $request['reply_markup'] === [
            'keyboard' => [[['text' => '🏠 Admin menu', 'style' => 'success']]],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ]);
});

it('opens the inline menu again from the persistent launcher without reinstalling it', function (string $label) {
    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => $label]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    Http::assertSentCount(1);
    expect(sentTexts()[0])->toStartWith('🏪 <b>Kharidai Admin</b>');
})->with([
    'current label' => '🏠 Admin menu',
    'label on keyboards installed before the icon' => 'Open admin menu',
]);

it('prompts for a name when Find is picked from the Telegram command list', function () {
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/find']), $headers)->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['text'] === "🔎 Send part of a product name.\n<i>Send /cancel to stop.</i>"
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

it('shortens variant names that repeat the product title', function () {
    $product = Product::factory()->create(['title' => 'Netflix']);
    ProductVariant::factory()->for($product)->create(['name' => 'Netflix - 1 Month']);

    $this->postJson(route('telegram.webhook', 'path-token'), botMessage(['text' => "/product {$product->id}"]), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    $reply = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))->sole()[0];
    expect($reply['text'])->toContain('🟢 1 Month ·')
        ->and(array_column(array_merge(...$reply['reply_markup']['inline_keyboard']), 'text'))->toContain('🟢 1 Month');
});

/**
 * The buttons of the last message the bot sent or redrew, by label.
 *
 * @return array<string, array<string, mixed>>
 */
function lastButtons(): array
{
    $reply = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') || str_ends_with($request->url(), '/editMessageText'))->last()[0];

    return array_column(array_merge(...($reply['reply_markup']['inline_keyboard'] ?? [])), null, 'text');
}

it('lists a batch\'s items left-aligned in the message and numbers their buttons', function () {
    $batch = ImportBatch::factory()->create();
    $items = ImportBatchItem::factory()->for($batch, 'batch')->count(9)->create();
    $items[0]->update(['decision' => ImportItemDecision::Skip, 'payload' => [...$items[0]->payload, 'name' => 'GPT <Pro> & Team 1M']]);
    $callback = app(CallbackStore::class)->button('Open', 'batch.show', ['id' => $batch->id])['callback_data'];

    $this->postJson(route('telegram.webhook', 'path-token'), botButton($callback), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();

    $reply = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/editMessageText'))->last()[0];
    $rows = $reply['reply_markup']['inline_keyboard'];

    expect($reply['text'])->toContain('<b>1.</b> ⏭ GPT &lt;Pro&gt; &amp; Team 1M · ')
        ->toContain('<b>8.</b> ⚪ '.e($items[7]->payload['name']))
        ->not->toContain('<b>9.</b>')
        ->and(array_column($rows[0], 'text'))->toBe(['⏭ 1', '⚪ 2', '⚪ 3', '⚪ 4'])
        ->and(array_column($rows[1], 'text'))->toBe(['⚪ 5', '⚪ 6', '⚪ 7', '⚪ 8'])
        ->and(array_column($rows[2], 'text'))->toBe(['📄 1/2', 'Next ▶️']);
});

it('edits a new import item and adds it to the catalog from the bot', function () {
    $item = ImportBatchItem::factory()->create();
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson($webhook, botMessage(['text' => '/batches']), $headers)->assertOk();
    $this->postJson($webhook, botButton(array_values(lastButtons())[0]['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botButton(lastButtons()['⚪ 1']['callback_data']), $headers)->assertOk();
    $itemButtons = lastButtons();

    $this->postJson($webhook, botButton($itemButtons['✏️ Title']['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botMessage(['text' => 'Renamed Product']), $headers)->assertOk();
    $this->postJson($webhook, botButton(lastButtons()['💱 Credit rate']['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botMessage(['text' => '100']), $headers)->assertOk();
    $this->postJson($webhook, botButton(lastButtons()['✨ New product']['callback_data']), $headers)->assertOk();

    expect($item->refresh())
        ->payload->product->title->toBe('Renamed Product')
        ->decision->toBe(ImportItemDecision::NewProduct)
        ->and($item->pricing_override['manual_npr_per_credit'])->toBe('100');

    $this->postJson($webhook, botButton(lastButtons()['🚀 Apply this item']['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botButton(lastButtons()['✅ Yes']['callback_data']), $headers)->assertOk();

    expect(Product::query()->where('title', 'Renamed Product')->sole())->is_visible->toBeFalse()
        ->and(collect(sentTexts())->last())->toStartWith('🚀 Applied to the catalog.');
});

it('links a new import item to a variant found by search', function () {
    $item = ImportBatchItem::factory()->create(['suggested_variant_ids' => []]);
    $variant = ProductVariant::factory()->for(Product::factory()->state(['title' => 'Spotify Premium']))->create();
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];
    $open = app(CallbackStore::class)->button('Open', 'item.show', ['id' => $item->id])['callback_data'];

    $this->postJson($webhook, botButton($open), $headers)->assertOk();
    $this->postJson($webhook, botButton(lastButtons()['🔗 Link variant']['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botButton(lastButtons()['🔎 Search']['callback_data']), $headers)->assertOk();
    $this->postJson($webhook, botMessage(['text' => 'spotify']), $headers)->assertOk();
    $this->postJson($webhook, botButton(array_values(lastButtons())[0]['callback_data']), $headers)->assertOk();

    expect($item->refresh())
        ->decision->toBe(ImportItemDecision::Link)
        ->target_variant_id->toBe($variant->id);
});

it('does not offer adding a sold-out import item to the catalog', function () {
    $item = ImportBatchItem::factory()->create();
    $item->update(['payload' => [...$item->payload, 'in_stock' => false]]);
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];
    $forged = app(CallbackStore::class)->button('New', 'item.decide', ['id' => $item->id, 'decision' => 'new_product'])['callback_data'];

    $this->postJson($webhook, botButton($forged), $headers)->assertOk();

    expect($item->refresh()->decision)->toBeNull()
        ->and(array_keys(lastButtons()))->toContain('🔗 Link variant', '⏭ Skip')
        ->not->toContain('✨ New product');
});

it('refuses a product description from the bot that tells guests how the order is fulfilled', function () {
    $product = Product::factory()->create(['description' => 'ReelBox streams films and series in 4K.']);
    $webhook = route('telegram.webhook', 'path-token');
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];
    $edit = app(CallbackStore::class)->button('Edit', 'product.edit', ['id' => $product->id, 'field' => 'description'])['callback_data'];

    $this->postJson($webhook, botButton($edit), $headers)->assertOk();
    $this->postJson($webhook, botMessage(['text' => 'ReelBox Premium on a shared account with full warranty.']), $headers)->assertOk();

    expect($product->refresh()->description)->toBe('ReelBox streams films and series in 4K.')
        ->and(collect(sentTexts())->last())->toContain(e('must not reveal how it is delivered or activated ("shared account"), or warranty terms ("warranty")'));
});

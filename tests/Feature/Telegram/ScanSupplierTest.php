<?php

use App\Enums\ImportBatchSource;
use App\Enums\ImportItemKind;
use App\Models\ImportBatch;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\User;
use App\Services\Telegram\Scanner\ScannerProcess;
use App\Services\Telegram\Scanner\ScannerSessionStore;
use App\Services\Telegram\Scanner\ScanSupplier;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->storagePath = storage_path('framework/testing/telegram-'.uniqid());
    config([
        'telegram.scanner.api_id' => 12345,
        'telegram.scanner.api_hash' => 'secret-api-hash',
        'telegram.scanner.node_bin' => PHP_BINARY,
        'telegram.scanner.script' => base_path('artisan'),
        'telegram.scanner.storage_path' => $this->storagePath,
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => 111,
        'telegram.admin.website_user_id' => User::factory()->create(['is_admin' => true])->id,
    ]);
    app(ScannerSessionStore::class)->saveSession('stored-session');
    Http::fake();
});

afterEach(fn () => File::deleteDirectory($this->storagePath));

function scannableSupplier(): Supplier
{
    return Supplier::factory()->create([
        'scan_enabled' => true,
        'telegram_bot_username' => '@example_shop_bot',
        'scan_recipe' => ['extract' => ['pattern' => '^(?<name>.+?) - (?<price>[\d.]+)', 'out_of_stock' => 'sold out']],
    ]);
}

/**
 * @param  list<array<string, mixed>>  $lines
 */
function fakeScanner(array $lines): void
{
    Process::fake(['*' => Process::result(output: implode("\n", array_map('json_encode', $lines)))]);
}

function botSaid(string $text): array
{
    return ['type' => 'result', 'messages' => [['id' => 1, 'text' => $text, 'buttons' => [], 'source_button' => null]], 'truncated' => false];
}

it('applies price and stock to linked offers and re-picks the supplier', function () {
    $supplier = scannableSupplier();
    $variant = ProductVariant::factory()->create(['supplier_id' => $supplier->id, 'supplier_cost_credits' => '2']);
    SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $variant->id, 'supplier_item_key' => 'name:netflix', 'supplier_item_name' => 'Netflix', 'cost_credits' => '2']);
    fakeScanner([['type' => 'session', 'session' => 'refreshed-session'], botSaid('Netflix - 2.50')]);

    $outcome = app(ScanSupplier::class)->scan($supplier);

    expect($outcome['ok'])->toBeTrue()
        ->and($outcome['updated'])->toBe(1)
        ->and($variant->refresh()->supplier_cost_credits)->toBe('2.50000000')
        ->and($supplier->refresh()->last_scanned_at)->not->toBeNull()
        ->and($supplier->next_scan_at?->isFuture())->toBeTrue()
        ->and(app(ScannerSessionStore::class)->session())->toBe('refreshed-session');
});

it('records how long a requested scan took and marks it finished', function () {
    $supplier = scannableSupplier();
    $supplier->forceFill(['scan_requested_at' => now()])->save();
    Process::fake(['*' => function () {
        test()->travel(75)->seconds();

        return Process::result(output: (string) json_encode(botSaid('Netflix - 2.50')));
    }]);

    app(ScanSupplier::class)->scan($supplier);

    $supplier->refresh();
    expect($supplier->last_scan_seconds)->toBe(75)
        ->and($supplier->scan_requested_at)->toBeNull()
        ->and($supplier->scan_started_at)->toBeNull();
});

it('scans a supplier asked for with "Scan now" before ones that are only overdue', function () {
    $overdue = scannableSupplier();
    $overdue->forceFill(['next_scan_at' => now()->subHours(3)])->save();
    $requested = scannableSupplier();
    app(ScanSupplier::class)->requestScan($requested);

    expect(app(ScanSupplier::class)->nextDue()?->id)->toBe($requested->id);
});

it('marks a requested scan finished when it fails', function () {
    $supplier = scannableSupplier();
    $supplier->forceFill(['scan_requested_at' => now(), 'last_scan_seconds' => 40])->save();
    fakeScanner([['type' => 'error', 'code' => 'RECIPE_MISMATCH', 'message' => 'No button matches the click in step 2.']]);

    app(ScanSupplier::class)->scan($supplier);

    $supplier->refresh();
    expect($supplier->last_scan_error_code)->toBe('RECIPE_MISMATCH')
        ->and($supplier->scan_requested_at)->toBeNull()
        ->and($supplier->scan_started_at)->toBeNull()
        ->and($supplier->last_scan_seconds)->toBe(40);
});

it('sends secrets to the scanner over stdin, never on the command line', function () {
    $supplier = scannableSupplier();
    fakeScanner([botSaid('Netflix - 2.50')]);

    app(ScanSupplier::class)->scan($supplier);

    Process::assertRan(fn (PendingProcess $process): bool => ! str_contains(json_encode($process->command), 'secret-api-hash')
        && ! str_contains(json_encode($process->command), 'stored-session')
        && str_contains((string) $process->input, 'secret-api-hash')
        && str_contains((string) $process->input, 'stored-session'));
});

it('raises items it has never seen in a batch for review', function () {
    $supplier = scannableSupplier();
    fakeScanner([botSaid('Spotify Family - 4')]);

    $outcome = app(ScanSupplier::class)->scan($supplier);

    $batch = ImportBatch::query()->with('items')->sole();
    expect($outcome['batch_id'])->toBe($batch->id)
        ->and($batch->source)->toBe(ImportBatchSource::Scan)
        ->and($batch->items->sole()->kind)->toBe(ImportItemKind::New)
        ->and(SupplierOffer::query()->sole()->product_variant_id)->toBeNull();
});

it('raises a new sold-out item for review only once it is back in stock', function () {
    $supplier = scannableSupplier();
    fakeScanner([botSaid('OrbitShield VPN - 4 sold out')]);

    $soldOut = app(ScanSupplier::class)->scan($supplier);
    fakeScanner([botSaid('OrbitShield VPN - 4')]);
    $restocked = app(ScanSupplier::class)->scan($supplier->refresh());

    $batch = ImportBatch::query()->with('items')->sole();
    expect($soldOut['batch_id'])->toBeNull()
        ->and($restocked['batch_id'])->toBe($batch->id)
        ->and($batch->items->sole()->payload['in_stock'])->toBeTrue()
        ->and(SupplierOffer::query()->sole()->product_variant_id)->toBeNull();
});

it('marks a linked item out of stock only after two full scans without it', function () {
    $supplier = scannableSupplier();
    $variant = ProductVariant::factory()->create();
    $offer = SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $variant->id, 'supplier_item_key' => 'name:netflix', 'in_stock' => true]);
    fakeScanner([botSaid('Spotify - 4')]);

    app(ScanSupplier::class)->scan($supplier);
    expect($offer->refresh()->in_stock)->toBeTrue();

    app(ScanSupplier::class)->scan($supplier);
    expect($offer->refresh()->in_stock)->toBeFalse();
});

it('treats a recipe that reads nothing as broken, not as an empty catalog', function () {
    $supplier = scannableSupplier();
    $offer = SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => ProductVariant::factory(), 'in_stock' => true]);
    fakeScanner([botSaid('Welcome! Our menu has moved.')]);

    app(ScanSupplier::class)->scan($supplier);
    app(ScanSupplier::class)->scan($supplier);

    expect($offer->refresh()->in_stock)->toBeTrue()
        ->and($offer->missing_scan_count)->toBe(0)
        ->and($supplier->refresh()->last_scan_error_code)->toBe('RECIPE_MISMATCH');
    Http::assertSentCount(1);
});

it('pauses a supplier for as long as Telegram asks', function () {
    $supplier = scannableSupplier();
    fakeScanner([['type' => 'error', 'code' => 'FLOOD_WAIT', 'seconds' => 600, 'message' => 'Wait.']]);

    app(ScanSupplier::class)->scan($supplier);

    $supplier->refresh();
    expect($supplier->scan_paused_until?->greaterThan(now()->addSeconds(600)))->toBeTrue()
        ->and(app(ScanSupplier::class)->nextDue())->toBeNull();
});

it('switches scanning off and alerts when the session expires', function () {
    $supplier = scannableSupplier();
    fakeScanner([['type' => 'error', 'code' => 'SESSION_INVALID', 'message' => 'Logged out.']]);

    app(ScanSupplier::class)->scan($supplier);

    expect(app(ScanSupplier::class)->blockedReason())->toBe('The scanner session expired. Run `php artisan telegram:scanner-login`.');
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'SESSION_INVALID'));
    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();
    Process::assertRanTimes(fn (): bool => true, 1);
});

it('keeps the bot username and recipe out of a saved and reported scan error', function () {
    $supplier = scannableSupplier();
    fakeScanner([['type' => 'error', 'code' => 'UNKNOWN', 'message' => 'No user has "example_shop_bot" as username; tried "sold out".']]);

    app(ScanSupplier::class)->scan($supplier);

    expect($supplier->refresh()->last_scan_error)->toBe('No user has "[hidden]" as username; tried "[hidden]".');
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], '[hidden]')
        && ! str_contains((string) $request['text'], 'example_shop_bot')
        && ! str_contains((string) $request['text'], 'sold out'));
});

it('keeps the recipe settings words readable in a scan error', function () {
    $supplier = scannableSupplier();
    $supplier->update(['scan_recipe' => ['extract' => ['scope' => 'message', 'key' => 'button', 'pattern' => 'Price:\s*(?<price>[\d.]+)']]]);
    fakeScanner([botSaid('Welcome! Our menu has moved.')]);

    app(ScanSupplier::class)->scan($supplier);

    expect($supplier->refresh()->last_scan_error)->toBe('The recipe read no items from 1 message(s). The supplier bot may have changed.');
});

it('scans the most overdue supplier from the scheduler and skips ones not due', function () {
    $due = scannableSupplier();
    $notDue = scannableSupplier();
    $notDue->forceFill(['next_scan_at' => now()->addHour()])->save();
    fakeScanner([botSaid('Netflix - 2')]);

    $this->artisan('suppliers:scan', ['--due' => true])->assertSuccessful();

    expect($due->refresh()->last_scanned_at)->not->toBeNull()
        ->and($notDue->refresh()->last_scanned_at)->toBeNull();
});

it('changes nothing on a dry run', function () {
    $supplier = scannableSupplier();
    fakeScanner([botSaid('Netflix - 2')]);

    $this->artisan('suppliers:scan', ['supplier' => $supplier->id, '--dry-run' => true])->assertSuccessful();

    expect(SupplierOffer::query()->count())->toBe(0)
        ->and($supplier->refresh()->last_scanned_at)->toBeNull();
});

it('refuses to log the scanner in without a terminal to ask for the code', function () {
    $this->artisan('telegram:scanner-login', ['--no-interaction' => true])
        ->expectsOutputToContain('run it in your own terminal')
        ->assertFailed();
});

it('reads answers whose text holds emoji, as the scanner writes them unescaped', function () {
    $supplier = scannableSupplier();
    SupplierOffer::factory()->for($supplier)->create(['supplier_item_key' => 'name:✅ netflix', 'supplier_item_name' => '✅ Netflix', 'cost_credits' => '2']);
    Process::fake(['*' => Process::result(output: json_encode(botSaid('✅ Netflix - 2.50'), JSON_UNESCAPED_UNICODE)."\n")]);

    $outcome = app(ScanSupplier::class)->scan($supplier);

    expect($outcome['ok'])->toBeTrue()
        ->and(SupplierOffer::query()->sole()->cost_credits)->toBe('2.50000000');
});

it('marks a known offer out of stock from a priceless sold-out line, keeping its cost', function () {
    $supplier = scannableSupplier();
    $supplier->update(['scan_recipe' => ['extract' => ['pattern' => '^(?<name>.+?) - (?:(?<price>[\d.]+)|sold out)$', 'out_of_stock' => 'sold out']]]);
    $offer = SupplierOffer::factory()->for($supplier)->create(['supplier_item_key' => 'name:netflix', 'supplier_item_name' => 'Netflix', 'cost_credits' => '2', 'in_stock' => true]);
    fakeScanner([botSaid("Netflix - sold out\nSpotify - sold out\nCanva - 1.50")]);

    $outcome = app(ScanSupplier::class)->scan($supplier);

    expect($outcome['ok'])->toBeTrue()
        ->and($offer->refresh()->in_stock)->toBeFalse()
        ->and($offer->cost_credits)->toBe('2.00000000')
        ->and(SupplierOffer::query()->where('supplier_item_key', 'name:spotify')->exists())->toBeFalse()
        ->and(ImportBatch::query()->sole()->items()->pluck('supplier_item_key')->all())->toBe(['name:canva']);
});

it('marks a variant out of stock and back in stock on its own when the supplier is verified', function () {
    $supplier = scannableSupplier();
    $supplier->update(['is_verified' => true]);
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $variant->id, 'supplier_item_key' => 'name:netflix', 'supplier_item_name' => 'Netflix', 'cost_credits' => '2']);

    fakeScanner([botSaid('Netflix - 2 sold out')]);
    app(ScanSupplier::class)->scan($supplier);
    $afterSellOut = $variant->refresh()->in_stock;

    fakeScanner([botSaid('Netflix - 2')]);
    app(ScanSupplier::class)->scan($supplier->refresh());

    expect($afterSellOut)->toBeFalse()
        ->and($variant->refresh()->in_stock)->toBeTrue();
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'marked out of stock automatically'));
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'restocked automatically'));
});

it('only alerts about a sell-out at a supplier that is not verified', function () {
    $supplier = scannableSupplier();
    $variant = ProductVariant::factory()->create();
    SupplierOffer::factory()->for($supplier)->create(['product_variant_id' => $variant->id, 'supplier_item_key' => 'name:netflix', 'supplier_item_name' => 'Netflix', 'cost_credits' => '2']);
    fakeScanner([botSaid('Netflix - 2 sold out')]);

    app(ScanSupplier::class)->scan($supplier);

    expect($variant->refresh()->in_stock)->toBeTrue();
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'It is still listed as in stock'));
});

it('takes nothing down when most of a verified supplier sells out in one scan', function () {
    $supplier = scannableSupplier();
    $supplier->update(['is_verified' => true]);
    $names = ['Netflix', 'Spotify', 'Canva', 'Disney', 'Hulu'];

    foreach ($names as $name) {
        SupplierOffer::factory()->for($supplier)->create(['supplier_item_key' => 'name:'.strtolower($name), 'supplier_item_name' => $name, 'cost_credits' => '2']);
    }

    fakeScanner([botSaid(implode("\n", array_map(fn (string $name): string => "{$name} - 2 sold out", $names)))]);

    app(ScanSupplier::class)->scan($supplier);

    expect(ProductVariant::query()->where('in_stock', false)->count())->toBe(0)
        ->and(SupplierOffer::query()->where('in_stock', true)->count())->toBe(0);
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'sold out in one scan'));
});

it('never connects while another run holds the scanner account, and records nothing', function () {
    $supplier = scannableSupplier();
    fakeScanner([botSaid('Netflix - 2.50')]);
    $held = app(ScannerSessionStore::class)->lock();

    $outcome = app(ScanSupplier::class)->scan($supplier);

    Process::assertNothingRan();
    Http::assertNothingSent();
    expect($outcome['error_code'])->toBe(ScannerProcess::BUSY)
        ->and($supplier->refresh()->last_scan_error_code)->toBeNull()
        ->and($supplier->next_scan_at)->toBeNull()
        ->and(app(ScannerSessionStore::class)->disabledReason())->toBeNull();

    flock($held, LOCK_UN);
    expect(app(ScanSupplier::class)->scan($supplier)['ok'])->toBeTrue();
});

it('never uses a session copied from another install, and says to log this one in', function () {
    $supplier = scannableSupplier();
    fakeScanner([botSaid('Netflix - 2.50')]);
    config(['app.url' => 'https://kharidai.com']);
    app(ScannerSessionStore::class)->saveSession('production-session');
    config(['app.url' => 'http://localhost:8000']);

    $outcome = app(ScanSupplier::class)->scan($supplier);

    Process::assertNothingRan();
    expect($outcome['error_code'])->toBe('SCANNER_OFF')
        ->and($outcome['error'])->toContain('another install (kharidai.com)')
        ->and(app(ScannerSessionStore::class)->session())->toBeNull();
});

it('lets the install that first reads a session saved in the old format keep it', function () {
    File::put($this->storagePath.'/session.enc', Crypt::encryptString('legacy-session'));

    expect(app(ScannerSessionStore::class)->session())->toBe('legacy-session');

    config(['app.url' => 'https://elsewhere.example']);
    expect(app(ScannerSessionStore::class)->session())->toBeNull();
});

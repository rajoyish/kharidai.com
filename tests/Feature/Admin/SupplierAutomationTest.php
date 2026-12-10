<?php

use App\Enums\CostBasis;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Procurement\SupplierPricingRule;
use App\Services\Telegram\Scanner\ScannerSessionStore;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function automationPayload(array $overrides = []): array
{
    return [
        'scan_enabled' => false,
        'default_cost_basis' => 'latest',
        'default_profit_mode' => 'margin',
        'default_target_margin_percent' => '20',
        'default_rounding' => 'nearest_10',
        ...$overrides,
    ];
}

it('stores bot details encrypted and saves the pricing rule', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();

    $response = $this->actingAs($admin)->patch(route('admin.suppliers.automation.update', $supplier), automationPayload([
        'telegram_bot_username' => 'example_shop_bot',
        'credentials' => 'api-key-123',
        'scan_recipe' => '{"steps":[{"send":"/start"}],"extract":{"pattern":"^(?<name>.+) - (?<price>[0-9.]+)$"}}',
        'default_cost_basis' => 'average',
    ]));

    $response->assertRedirect();
    $supplier->refresh();
    expect($supplier->telegram_bot_username)->toBe('@example_shop_bot')
        ->and($supplier->credentials)->toBe('api-key-123')
        ->and($supplier->scan_recipe)->toBe(['steps' => [['send' => '/start']], 'extract' => ['pattern' => '^(?<name>.+) - (?<price>[0-9.]+)$']])
        ->and($supplier->default_cost_basis)->toBe(CostBasis::Average);
    $raw = DB::table('suppliers')->where('id', $supplier->id)->first();
    expect($raw->telegram_bot_username)->not->toContain('example_shop_bot')
        ->and($raw->credentials)->not->toContain('api-key-123');
});

it('keeps a stored secret when its field is left blank and removes it when cleared', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['telegram_bot_username' => '@kept_bot', 'credentials' => 'old']);

    $this->actingAs($admin)->patch(route('admin.suppliers.automation.update', $supplier), automationPayload([
        'telegram_bot_username' => '',
        'clear' => ['credentials'],
    ]));

    $supplier->refresh();
    expect($supplier->telegram_bot_username)->toBe('@kept_bot')
        ->and($supplier->credentials)->toBeNull();
});

it('sends only whether the bot username and login details are set to the supplier page', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['telegram_bot_username' => '@secret_bot', 'credentials' => 'top-secret']);

    $response = $this->actingAs($admin)->get(route('admin.suppliers.show', $supplier));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('automation.has_telegram_bot_username', true)
            ->where('automation.has_credentials', true)
            ->where('automation.has_scan_recipe', false)
            ->where('automation.scan_recipe', null))
        ->assertDontSee('secret_bot')
        ->assertDontSee('top-secret');
});

it('sends the saved scan recipe to the supplier page for editing', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $recipe = ['steps' => [['send' => '/start']], 'extract' => ['pattern' => '^(?<name>.+) - (?<price>[0-9.]+)$']];
    $supplier = Supplier::factory()->create(['scan_recipe' => $recipe]);

    $response = $this->actingAs($admin)->get(route('admin.suppliers.show', $supplier));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('automation.has_scan_recipe', true)
            ->where('automation.scan_recipe', fn (string $json): bool => json_decode($json, true) === $recipe));
});

it('gives the bot username to the copy button only when asked for', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['telegram_bot_username' => '@secret_bot']);

    $this->actingAs($admin)
        ->getJson(route('admin.suppliers.automation.bot-username', $supplier))
        ->assertOk()
        ->assertExactJson(['telegram_bot_username' => '@secret_bot']);
});

it('answers not found for the bot username when none is set', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();

    $this->actingAs($admin)
        ->getJson(route('admin.suppliers.automation.bot-username', $supplier))
        ->assertNotFound();
});

it('keeps the bot username from non-admins', function () {
    $supplier = Supplier::factory()->create(['telegram_bot_username' => '@secret_bot']);

    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->getJson(route('admin.suppliers.automation.bot-username', $supplier))
        ->assertForbidden();
});

it('never serializes supplier secrets', function () {
    $supplier = Supplier::factory()->make(['telegram_bot_username' => '@secret_bot', 'credentials' => 'x', 'scan_recipe' => ['a' => 1]]);

    expect($supplier->toArray())->not->toHaveKeys(Supplier::SECRET_FIELDS);
});

it('rejects invalid bot settings', function (array $input, string $field, string $message) {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();

    $response = $this->actingAs($admin)->patch(route('admin.suppliers.automation.update', $supplier), automationPayload($input));

    $response->assertSessionHasErrors([$field => $message]);
    expect($supplier->refresh()->scan_recipe)->toBeNull();
})->with([
    'username that is not a bot' => [['telegram_bot_username' => '@someone'], 'telegram_bot_username', 'Enter a bot username like @example_shop_bot.'],
    'recipe that is not JSON' => [['scan_recipe' => '{oops'], 'scan_recipe', 'The recipe must be valid JSON.'],
    'recipe that is not an object' => [['scan_recipe' => '5'], 'scan_recipe', 'The recipe must be a JSON object.'],
]);

it('forbids non-admins from changing bot settings', function () {
    $supplier = Supplier::factory()->create();

    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->patch(route('admin.suppliers.automation.update', $supplier), automationPayload(['credentials' => 'x']))
        ->assertForbidden();

    expect($supplier->refresh()->credentials)->toBeNull();
});

it('refuses a scan recipe that cannot read prices', function (string $recipe, string $error) {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();

    $this->actingAs($admin)
        ->patch(route('admin.suppliers.automation.update', $supplier), automationPayload(['scan_recipe' => $recipe]))
        ->assertSessionHasErrors(['scan_recipe' => $error]);

    expect($supplier->refresh()->scan_recipe)->toBeNull();
})->with([
    'no extract' => ['{"steps":[{"send":"/start"}]}', 'The recipe needs "extract.pattern".'],
    'no price group' => ['{"extract":{"pattern":"^(?<name>.+)$"}}', 'The pattern needs a (?<price>...) group.'],
    'broken regex' => ['{"extract":{"pattern":"(?<price>[0-9"}}', '"extract.pattern" is not a valid regular expression.'],
]);

it('queues a scan for the next scheduler run', function () {
    config(['telegram.scanner.api_id' => 1, 'telegram.scanner.api_hash' => 'hash']);
    $this->mock(ScannerSessionStore::class, function ($mock): void {
        $mock->shouldReceive('disabledReason')->andReturnNull();
        $mock->shouldReceive('foreignSessionReason')->andReturnNull();
        $mock->shouldReceive('hasSession')->andReturnTrue();
    });
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create([
        'scan_enabled' => true,
        'telegram_bot_username' => '@example_shop_bot',
        'scan_recipe' => ['extract' => ['pattern' => '(?<name>.+) (?<price>[0-9.]+)']],
    ]);

    $this->actingAs($admin)->post(route('admin.suppliers.automation.scan', $supplier))->assertRedirect();

    $supplier->refresh();
    expect($supplier->next_scan_at?->isFuture())->toBeFalse()
        ->and($supplier->scan_requested_at)->not->toBeNull()
        ->and($supplier->scan_paused_until)->toBeNull();
});

it('shows a requested scan queued for the next tick, then running against the last run', function () {
    $this->travelTo(now()->setTime(10, 2));
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['scan_requested_at' => now(), 'last_scan_seconds' => 90]);

    $this->actingAs($admin)->get(route('admin.suppliers.show', $supplier))
        ->assertInertia(fn (Assert $page) => $page
            ->where('automation.scanner.task.status', 'pending')
            ->where('automation.scanner.task.starts_at', now()->setTime(10, 5)->toIso8601String())
            ->where('automation.scanner.task.expected_seconds', 90));

    $supplier->forceFill(['scan_started_at' => now()])->save();

    $this->actingAs($admin)->get(route('admin.suppliers.show', $supplier))
        ->assertInertia(fn (Assert $page) => $page
            ->where('automation.scanner.task.status', 'running')
            ->where('automation.scanner.task.started_at', now()->toIso8601String()));
});

it('stops showing a scan that died mid-run as running', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['scan_started_at' => now()->subHour()]);

    $this->actingAs($admin)->get(route('admin.suppliers.show', $supplier))
        ->assertInertia(fn (Assert $page) => $page->where('automation.scanner.task', null));
});

it('keeps a Telegram flood wait when a manual scan is requested', function () {
    $this->freezeTime();
    $admin = User::factory()->create(['is_admin' => true]);
    $pausedUntil = now()->addHour();
    $nextScanAt = now()->addMinutes(30);
    $supplier = Supplier::factory()->create([
        'scan_enabled' => true,
        'telegram_bot_username' => fake()->lexify('qa_????????_bot'),
        'scan_recipe' => ['extract' => ['pattern' => '(?<price>1)']],
        'scan_paused_until' => $pausedUntil,
        'next_scan_at' => $nextScanAt,
    ]);

    $this->actingAs($admin)->post(route('admin.suppliers.automation.scan', $supplier))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast', [
            'type' => 'error',
            'message' => 'Telegram paused scanning until '.$pausedUntil->setTimezone('Asia/Kathmandu')->format('j M Y, g:i A').'.',
        ]);

    $supplier->refresh();
    expect($supplier->scan_paused_until?->timestamp)->toBe($pausedUntil->timestamp);
    expect($supplier->next_scan_at?->timestamp)->toBe($nextScanAt->timestamp);
});

it('refuses to queue a scan that the scheduler would never run', function (array $attributes, string $reason) {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create($attributes);

    $this->actingAs($admin)
        ->post(route('admin.suppliers.automation.scan', $supplier))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast', ['type' => 'error', 'message' => $reason]);

    expect($supplier->refresh()->next_scan_at)->toBeNull();
})->with([
    'no bot or recipe' => [[], 'Set the bot username and a scan recipe first.'],
    'scanning switched off' => [['telegram_bot_username' => '@example_shop_bot', 'scan_recipe' => ['extract' => ['pattern' => '(?<price>1)']]], 'Switch on "Scan this supplier" first.'],
    'scanner not configured' => [['scan_enabled' => true, 'telegram_bot_username' => '@example_shop_bot', 'scan_recipe' => ['extract' => ['pattern' => '(?<price>1)']]], 'TELEGRAM_API_ID and TELEGRAM_API_HASH are not set.'],
]);

it('lets a supplier without its own margin use the shop default', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create(['default_target_margin_percent' => null]);

    $this->actingAs($admin)
        ->patch(route('admin.suppliers.automation.update', $supplier), automationPayload(['default_target_margin_percent' => '', 'telegram_bot_username' => '@example_shop_bot']))
        ->assertSessionHasNoErrors();

    expect($supplier->refresh()->default_target_margin_percent)->toBeNull()
        ->and($supplier->telegram_bot_username)->toBe('@example_shop_bot')
        ->and(app(SupplierPricingRule::class)->quoteInput($supplier, '1')['target_margin_percent'])->toBe('20');
});

it('marks a supplier verified so its scans change stock', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $supplier = Supplier::factory()->create();

    $this->actingAs($admin)
        ->patch(route('admin.suppliers.automation.update', $supplier), automationPayload(['is_verified' => true]))
        ->assertRedirect();

    expect($supplier->refresh()->is_verified)->toBeTrue();
});

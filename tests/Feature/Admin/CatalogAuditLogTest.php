<?php

use App\Enums\CatalogChangeSource;
use App\Models\CatalogAuditLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('lists catalog changes newest first with what changed', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create(['name' => '1 Month']);
    CatalogAuditLog::record($variant, 'active_offer_changed', CatalogChangeSource::Scan, null, ['supplier_id' => null], ['supplier_id' => 1]);
    CatalogAuditLog::record($variant, 'active_offer_changed', CatalogChangeSource::AdminPanel, $admin, ['supplier_id' => 1], ['supplier_id' => 2]);

    $response = $this->actingAs($admin)->get(route('admin.catalog-audit.index'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Admin/CatalogAudit/Index')
        ->where('logs.data.0.source_label', 'Admin panel')
        ->where('logs.data.0.user_name', $admin->name)
        ->where('logs.data.0.subject', $variant->product->title.' · 1 Month')
        ->where('logs.data.1.source_label', 'Supplier scan'));
});

it('names a change whose subject was deleted', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $variant = ProductVariant::factory()->create();
    CatalogAuditLog::record($variant, 'active_offer_changed', CatalogChangeSource::Scan, null, null, null);
    $variant->delete();

    $response = $this->actingAs($admin)->get(route('admin.catalog-audit.index'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('logs.data.0.subject', "ProductVariant #{$variant->id} (deleted)"));
});

it('forbids non-admins from reading the audit log', function () {
    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->get(route('admin.catalog-audit.index'))
        ->assertForbidden();
});

it('names products and suppliers instead of showing ids', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $product = Product::factory()->create(['title' => 'Netflix']);
    $variant = ProductVariant::factory()->create();
    $supplier = Supplier::factory()->create(['name' => 'Example Shop']);
    CatalogAuditLog::record($variant, 'active_offer_changed', CatalogChangeSource::AdminPanel, $admin, ['supplier_id' => null], ['supplier_id' => $supplier->id]);
    CatalogAuditLog::record($product, 'product_created', CatalogChangeSource::ImportBatch, $admin, null, ['title' => 'Netflix']);

    $this->actingAs($admin)->get(route('admin.catalog-audit.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('logs.data.0.subject', 'Netflix')
            ->where('logs.data.1.after.supplier_id', 'Example Shop')
            ->where('logs.data.1.before.supplier_id', null));
});

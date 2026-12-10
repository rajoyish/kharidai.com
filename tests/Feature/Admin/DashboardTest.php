<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('charts completed sales for each of the last eight months', function () {
    $this->travelTo('2026-12-10 12:00:00');
    $admin = User::factory()->create(['is_admin' => true, 'created_at' => '2026-01-05']);
    User::factory()->create(['created_at' => '2026-12-03']);

    $orderOf = function (string $status, string $createdAt, int $price) use ($admin): Order {
        $order = Order::factory()->for($admin)->create(['status' => $status, 'created_at' => $createdAt]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_variant_id' => ProductVariant::factory()->create()->id,
            'price' => $price,
            'purchase_price' => 0,
            'quantity' => 1,
        ]);

        return $order;
    };

    $orderOf('completed', '2026-12-02 10:00:00', 1500);
    $orderOf('completed', '2026-11-15 10:00:00', 1000);
    $orderOf('completed', '2026-03-15 10:00:00', 700);
    $orderOf('pending', '2026-12-09 10:00:00', 400);

    $this->actingAs($admin)
        ->get(route('admin.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Dashboard')
            ->where('stats.total_orders', 4)
            ->where('stats.completed_orders', 3)
            ->where('stats.new_users_this_month', 1)
            ->has('stats.sales_by_month', 8)
            ->where('stats.sales_by_month.0.month', '2026-05')
            ->where('stats.pending_orders', 1)
            ->where('stats.delivering_orders', 0)
            ->where('stats.sales_by_month.6.sales', 1000)
            ->where('stats.sales_by_month.7', ['month' => '2026-12', 'label' => 'Dec 2026', 'sales' => 1500, 'profit' => 1500])
        );
});

test('guests are redirected to the login page', function () {
    $response = $this->get(route('admin.dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated admin users can visit the dashboard', function () {
    $user = User::factory()->create(['is_admin' => true]);
    $this->actingAs($user);

    $response = $this->get(route('admin.dashboard'));
    $response->assertOk();
});

test('non-admin users cannot visit the dashboard', function () {
    $user = User::factory()->create(['is_admin' => false]);
    $this->actingAs($user);

    $response = $this->get(route('admin.dashboard'));
    $response->assertForbidden(); // Assuming admin middleware returns 403 or redirect
});

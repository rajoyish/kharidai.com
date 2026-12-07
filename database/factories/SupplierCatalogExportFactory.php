<?php

namespace Database\Factories;

use App\Enums\SupplierCatalogExportStatus;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierCatalogExport>
 */
class SupplierCatalogExportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supplier_id' => Supplier::factory(),
            'status' => SupplierCatalogExportStatus::Pending,
            'full_catalog' => true,
            'requested_at' => now(),
        ];
    }

    /**
     * @param  list<array{key: string, name: string, cost_credits: string|null, in_stock: bool}>  $items
     */
    public function ready(array $items): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SupplierCatalogExportStatus::Ready,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'items' => $items,
            'items_full_catalog' => $attributes['full_catalog'] ?? true,
            'read_at' => now(),
        ]);
    }
}

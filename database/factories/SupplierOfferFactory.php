<?php

namespace Database\Factories;

use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierOffer>
 */
class SupplierOfferFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = $this->faker->words(3, true);

        return [
            'supplier_id' => Supplier::factory(),
            'product_variant_id' => ProductVariant::factory(),
            'supplier_item_key' => $this->faker->unique()->uuid(),
            'supplier_item_name' => $name,
            'cost_credits' => (string) $this->faker->randomFloat(2, 1, 50),
            'in_stock' => true,
            'last_seen_at' => now(),
        ];
    }

    public function outOfStock(): static
    {
        return $this->state(fn (array $attributes) => ['in_stock' => false]);
    }

    /**
     * Seen at the supplier but not yet linked to a catalog variant.
     */
    public function unlinked(): static
    {
        return $this->state(fn (array $attributes) => ['product_variant_id' => null]);
    }
}

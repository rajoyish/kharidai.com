<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductVariant>
 */
class ProductVariantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'name' => $this->faker->word(),
            'price_npr' => $this->faker->randomFloat(2, 100, 10000),
            'purchase_price_npr' => $this->faker->randomFloat(2, 50, 5000),
            'show_pricing' => true,
            'validity_months' => null,
        ];
    }

    public function outOfStock(): static
    {
        return $this->state(fn (array $attributes) => ['in_stock' => false]);
    }

    /**
     * Taken off sale by a verified supplier's scan rather than by an admin.
     */
    public function autoOutOfStock(): static
    {
        return $this->state(fn (array $attributes) => ['in_stock' => false, 'auto_out_of_stock_at' => now()]);
    }
}

<?php

namespace Database\Factories;

use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportBatchItem>
 */
class ImportBatchItemFactory extends Factory
{
    /**
     * Define the model's default state: a new item proposing a product.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = ucwords($this->faker->words(2, true));

        return [
            'import_batch_id' => ImportBatch::factory(),
            'kind' => ImportItemKind::New,
            'supplier_item_key' => $this->faker->unique()->uuid(),
            'payload' => [
                'name' => $title.' 1 Month',
                'cost_credits' => '2.50000000',
                'in_stock' => true,
                'product' => ['title' => $title, 'type' => 'digital', 'description' => 'A short description.'],
                'variant' => ['name' => '1 Month', 'details' => null, 'hidden_description' => 'Activation steps.'],
                'guide' => null,
            ],
            'status' => ImportItemStatus::Pending,
        ];
    }
}

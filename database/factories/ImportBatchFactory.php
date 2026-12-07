<?php

namespace Database\Factories;

use App\Enums\ImportBatchSource;
use App\Enums\ImportBatchStatus;
use App\Models\ImportBatch;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportBatch>
 */
class ImportBatchFactory extends Factory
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
            'source' => ImportBatchSource::Upload,
            'status' => ImportBatchStatus::Pending,
        ];
    }
}

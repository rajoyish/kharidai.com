<?php

namespace Database\Factories;

use App\Enums\CatalogEnrichmentStatus;
use App\Models\CatalogEnrichment;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CatalogEnrichment>
 */
class CatalogEnrichmentFactory extends Factory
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
            'status' => CatalogEnrichmentStatus::Pending,
            'model' => 'claude-haiku-5-5',
            'requested_at' => now(),
        ];
    }

    /**
     * A finished run holding an enriched file that passed the upload check.
     *
     * @param  array<string, mixed>  $file
     */
    public function ready(array $file): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CatalogEnrichmentStatus::Ready,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'items_total' => count($file['items'] ?? []),
            'items_done' => count($file['items'] ?? []),
            'result' => $file,
            'check' => ['passed' => true, 'items_count' => count($file['items'] ?? []), 'errors' => [], 'warnings' => []],
            'review_plan' => [],
            'source_read_at' => now(),
        ]);
    }
}

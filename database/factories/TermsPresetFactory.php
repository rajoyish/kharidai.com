<?php

namespace Database\Factories;

use App\Models\TermsPreset;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TermsPreset>
 */
class TermsPresetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => rtrim(fake()->sentence(3), '.'),
            'body' => '<p>'.fake()->sentence().'</p>',
            'match_validity_months' => null,
            'match_name_contains' => null,
        ];
    }

    /**
     * Auto-assigned to new variants with this validity.
     */
    public function forValidity(int $months): static
    {
        return $this->state(['match_validity_months' => $months]);
    }

    /**
     * Auto-assigned to new variants whose name contains this word.
     */
    public function forNameContaining(string $word): static
    {
        return $this->state(['match_name_contains' => $word]);
    }
}

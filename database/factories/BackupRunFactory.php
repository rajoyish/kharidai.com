<?php

namespace Database\Factories;

use App\Enums\BackupRunStatus;
use App\Enums\BackupType;
use App\Models\BackupRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupRun>
 */
class BackupRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => BackupType::Full,
            'status' => BackupRunStatus::Pending,
        ];
    }

    public function running(): static
    {
        return $this->state(fn () => [
            'status' => BackupRunStatus::Running,
            'started_at' => now(),
        ]);
    }
}

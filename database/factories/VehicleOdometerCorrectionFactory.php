<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\VehicleOdometerCorrection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pass the vehicle with ->for($vehicle) or a vehicle_id attribute; vehicles have no factory.
 *
 * @extends Factory<VehicleOdometerCorrection>
 */
class VehicleOdometerCorrectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'status' => VehicleOdometerCorrection::STATUS_PENDING,
            'current_reading_km' => 15000,
            'current_source' => 'fuel_log',
            'current_recorded_at' => now(),
            'corrected_reading_km' => 1500,
            'reason' => fake()->sentence(8),
            'evidence_reference' => null,
            'requested_by' => User::factory(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (): array => [
            'status' => VehicleOdometerCorrection::STATUS_APPROVED,
            'reviewed_by' => User::factory(),
            'reviewed_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => [
            'status' => VehicleOdometerCorrection::STATUS_REJECTED,
            'reviewed_by' => User::factory(),
            'reviewed_at' => now(),
            'review_note' => 'Reading confirmed on the dashboard.',
        ]);
    }
}

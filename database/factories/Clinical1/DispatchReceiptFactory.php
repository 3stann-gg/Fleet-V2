<?php

namespace Database\Factories\Clinical1;

use App\Models\Clinical1\DispatchReceipt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DispatchReceipt> */
final class DispatchReceiptFactory extends Factory
{
    public function definition(): array
    {
        $payload = [
            'destination_zone' => 'WARD',
            'needs' => ['wheelchair' => true],
            'passenger_count' => 1,
            'pickup_zone' => 'ER',
            'priority' => 'ROUTINE',
            'request_ref' => (string) Str::uuid(),
        ];

        return [
            ...$payload,
            'external_id' => (string) Str::uuid(),
            'reference_digest' => hash('sha256', $payload['request_ref']),
            'idempotency_digest' => hash('sha256', (string) Str::uuid()),
            'payload_digest' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
        ];
    }
}

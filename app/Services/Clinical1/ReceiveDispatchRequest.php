<?php

namespace App\Services\Clinical1;

use App\Models\Clinical1\DispatchReceipt;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ReceiveDispatchRequest
{
    /**
     * @param  array{request_ref: string, priority: string, pickup_zone: string, destination_zone: string, passenger_count: int, needs: array<string, bool>}  $payload
     * @return array{DispatchReceipt, bool}
     */
    public function receive(array $payload, string $idempotencyKey): array
    {
        $identity = [
            'idempotency_digest' => hash('sha256', $idempotencyKey),
            'reference_digest' => hash('sha256', $payload['request_ref']),
            'payload_digest' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
        ];
        $connection = (new DispatchReceipt)->getConnection();

        try {
            $receipt = $connection->transaction(
                fn () => DispatchReceipt::query()->create([
                    ...$identity,
                    ...$payload,
                    'external_id' => (string) Str::uuid(),
                ]),
                attempts: 3,
            );

            return [$receipt, true];
        } catch (UniqueConstraintViolationException $failure) {
            $matches = DispatchReceipt::query()->useWritePdo()
                ->where('idempotency_digest', $identity['idempotency_digest'])
                ->orWhere('reference_digest', $identity['reference_digest'])
                ->get();

            if ($matches->isEmpty()) {
                throw $failure;
            }

            $receipt = $matches->first();
            if ($matches->count() !== 1 || $receipt->only(array_keys($identity)) !== $identity) {
                throw new ConflictHttpException('The request reference or idempotency key is already in use.');
            }

            return [$receipt, false];
        }
    }
}

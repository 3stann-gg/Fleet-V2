<?php

namespace App\Services\Clinical1;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class StatusEvent
{
    private const TRANSITIONS = [
        'REQUESTED' => ['ACCEPTED', 'CANCELLED'],
        'ACCEPTED' => ['DISPATCHED', 'CANCELLED'],
        'DISPATCHED' => ['ARRIVED', 'CANCELLED'],
        'ARRIVED' => ['COMPLETED'],
    ];

    public function __construct(
        public string $eventId,
        public string $externalId,
        string $previousStatus,
        public string $status,
        public ?string $vehicleRef = null,
        public ?CarbonImmutable $etaAt = null,
    ) {
        if (! Str::isUuid($eventId) || ! Str::isUuid($externalId)
            || ! in_array($status, self::TRANSITIONS[$previousStatus] ?? [], true)
            || ($vehicleRef !== null && (trim($vehicleRef) === '' || strlen($vehicleRef) > 191
                || preg_match('/\A[^\p{Cc}]+\z/u', $vehicleRef) !== 1))) {
            throw new InvalidArgumentException('Invalid Clinical 1 status event identity, transition, or vehicle reference.');
        }
    }

    public function body(): string
    {
        $payload = ['event_id' => $this->eventId, 'external_id' => $this->externalId, 'status' => $this->status];
        if ($this->vehicleRef !== null) {
            $payload['vehicle_ref'] = $this->vehicleRef;
        }
        if ($this->etaAt !== null) {
            $payload['eta_at'] = $this->etaAt->utc()->toIso8601String();
        }

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}

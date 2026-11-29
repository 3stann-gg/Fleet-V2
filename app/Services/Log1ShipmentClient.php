<?php

namespace App\Services;

use App\Exceptions\Log1ApiException;
use App\Exceptions\Log1ShipmentException;
use App\Support\Log1ShipmentId;
use InvalidArgumentException;
use stdClass;

final class Log1ShipmentClient
{
    public function __construct(private readonly Log1HttpClient $httpClient) {}

    /**
     * @return array{data: list<array>, meta: array{next_cursor: ?string}}
     */
    public function listShipments(int $limit = 25, ?string $cursor = null): array
    {
        if ($limit < 1 || $limit > 100 || $cursor === '') {
            throw new InvalidArgumentException('Invalid LOG 1 shipment pagination.');
        }

        $query = ['limit' => $limit];
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }

        $page = $this->get('/shipments', $query);
        if (! is_array($page->data ?? null) || count($page->data) > $limit
            || ! ($page->meta ?? null) instanceof stdClass || ! property_exists($page->meta, 'next_cursor')
            || ($page->meta->next_cursor !== null && (! is_string($page->meta->next_cursor) || $page->meta->next_cursor === ''))
        ) {
            $this->invalidResponse();
        }

        $shipments = [];
        foreach ($page->data as $item) {
            $shipment = $this->validateShipment($item);
            if (! $shipment['eligible_for_fleet']) {
                $this->invalidResponse();
            }

            $shipments[] = $shipment;
        }

        return [
            'data' => $shipments,
            'meta' => ['next_cursor' => $page->meta->next_cursor],
        ];
    }

    /** @return array<string, mixed> */
    public function getShipment(string $shipmentId): array
    {
        if (! Log1ShipmentId::isValid($shipmentId)) {
            throw new InvalidArgumentException('Invalid LOG 1 shipment ID.');
        }

        $shipment = $this->validateShipment($this->get('/shipments/'.$shipmentId)->data ?? null);
        if ($shipment['shipment_id'] !== $shipmentId) {
            $this->invalidResponse();
        }

        return $shipment;
    }

    /** @param array{limit?: int, cursor?: string} $query */
    private function get(string $path, array $query = []): stdClass
    {
        try {
            $payload = $this->httpClient->getJson($path, $query);
        } catch (Log1ApiException $failure) {
            throw match ($failure->errorCode) {
                'INTEGRATION_DISABLED' => new Log1ShipmentException('INTEGRATION_DISABLED', $failure->getMessage()),
                'LOG1_API_AUTHENTICATION_FAILED' => new Log1ShipmentException('SHIPMENT_API_AUTHENTICATION_FAILED', $failure->getMessage()),
                'LOG1_API_FORBIDDEN' => new Log1ShipmentException('SHIPMENT_API_FORBIDDEN', $failure->getMessage()),
                'LOG1_API_NOT_CONFIGURED' => new Log1ShipmentException('SHIPMENT_API_NOT_CONFIGURED', 'LOG 1 shipment API configuration is incomplete.'),
                'LOG1_API_CONNECTION_FAILED' => new Log1ShipmentException('SHIPMENT_API_UNAVAILABLE', 'Could not connect to the LOG 1 shipment API.'),
                'LOG1_API_NOT_FOUND' => $path === '/shipments'
                    ? new Log1ShipmentException('SHIPMENT_API_UNAVAILABLE', 'LOG 1 shipment API is unavailable.')
                    : new Log1ShipmentException('SHIPMENT_NOT_FOUND', 'LOG 1 shipment is unavailable.'),
                'LOG1_API_RATE_LIMITED' => new Log1ShipmentException('SHIPMENT_API_RATE_LIMITED', 'LOG 1 shipment API is rate-limited.'),
                'LOG1_API_INVALID_RESPONSE' => new Log1ShipmentException('SHIPMENT_API_INVALID_RESPONSE', 'LOG 1 returned an invalid shipment response.'),
                default => new Log1ShipmentException('SHIPMENT_API_UNAVAILABLE', 'LOG 1 shipment API is unavailable.'),
            };
        }

        if (! $payload instanceof stdClass) {
            $this->invalidResponse();
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function validateShipment(mixed $item): array
    {
        if (! $item instanceof stdClass || ! Log1ShipmentId::isValid($item->shipment_id ?? null)
            || ! $this->nonblank($item->shipment_number ?? null) || ! $this->nonblank($item->status ?? null)
            || ! is_bool($item->eligible_for_fleet ?? null) || ! is_bool($item->is_cold_chain ?? null)
        ) {
            $this->invalidResponse();
        }

        $shipment = [
            'shipment_id' => $item->shipment_id,
            'shipment_number' => $item->shipment_number,
            'status' => $item->status,
            'eligible_for_fleet' => $item->eligible_for_fleet,
            'pickup' => $this->validateLocation($item->pickup ?? null, $item->eligible_for_fleet),
            'destination' => $this->validateLocation($item->destination ?? null, $item->eligible_for_fleet),
            'is_cold_chain' => $item->is_cold_chain,
        ];

        foreach (['estimated_delivery_date', 'po_number', 'supplier_name', 'tracking_number'] as $field) {
            if (! property_exists($item, $field)) {
                continue;
            }

            $value = $item->{$field};
            if ($value !== null && ! is_string($value)) {
                $this->invalidResponse();
            }

            if ($field === 'estimated_delivery_date' && $value !== null
                && (! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $date)
                    || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1]))
            ) {
                $this->invalidResponse();
            }

            $shipment[$field] = $value;
        }

        return $shipment;
    }

    /** @return array{name: string, address: ?string} */
    private function validateLocation(mixed $location, bool $addressRequired): array
    {
        if (! $location instanceof stdClass || ! $this->nonblank($location->name ?? null)
            || ! property_exists($location, 'address')
            || (($addressRequired || $location->address !== null)
                && (! $this->nonblank($location->address) || mb_strlen($location->address) > 255))
        ) {
            $this->invalidResponse();
        }

        return ['name' => $location->name, 'address' => $location->address];
    }

    private function nonblank(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private function invalidResponse(): never
    {
        throw new Log1ShipmentException('SHIPMENT_API_INVALID_RESPONSE', 'LOG 1 returned an invalid shipment response.');
    }
}

<?php

namespace App\Services;

use App\Exceptions\Log1ApiException;
use InvalidArgumentException;
use stdClass;

final class SupplierPickupClient
{
    public function __construct(private readonly Log1HttpClient $httpClient) {}

    /** @return array{data: list<array<string, mixed>>, current_page: int, per_page: int, total: int, last_page: int} */
    public function listPickups(int $page = 1, int $perPage = 25, bool $forPolling = false): array
    {
        if ($page < 1 || $perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('Supplier pickups require a positive page and a page size from 1 to 100.');
        }

        $payload = $this->httpClient->getSupplierPickups(['per_page' => $perPage, 'page' => $page], $forPolling);
        if (! $payload instanceof stdClass || ! is_array($payload->data ?? null)
            || ($payload->current_page ?? null) !== $page || ($payload->per_page ?? null) !== $perPage
            || ! is_int($payload->total ?? null) || $payload->total < 0
            || ! property_exists($payload, 'from') || ! property_exists($payload, 'to')
        ) {
            $this->invalidResponse();
        }

        $total = $payload->total;
        $count = count($payload->data);
        $lastPage = $total === 0 ? 1 : intdiv($total - 1, $perPage) + 1;
        if (($payload->last_page ?? null) !== $lastPage || $count > $perPage || $count > $total
            || ($count > 0 && $page - 1 > intdiv($total - $count, $perPage))
        ) {
            $this->invalidResponse();
        }

        $offset = $count === 0 ? 0 : ($page - 1) * $perPage;
        if ($payload->from !== ($count === 0 ? null : $offset + 1) || $payload->to !== ($count === 0 ? null : $offset + $count)) {
            $this->invalidResponse();
        }

        $pickups = array_map($this->normalize(...), $payload->data);
        if (count(array_unique(array_column($pickups, 'delivery_id'))) !== $count
            || count(array_unique(array_column($pickups, 'asn_number'))) !== $count
        ) {
            $this->invalidResponse();
        }

        return ['data' => $pickups, 'current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage];
    }

    /** @return array<string, mixed> */
    public function getPickup(string $asn): array
    {
        $payload = $this->httpClient->getSupplierPickup($asn);
        $pickup = $payload instanceof stdClass ? ($payload->data ?? null) : null;
        if (! $pickup instanceof stdClass || ($pickup->asn_number ?? null) !== $asn) {
            $this->invalidResponse();
        }

        return $this->normalize($pickup);
    }

    /** @return array<string, mixed> */
    private function normalize(mixed $pickup): array
    {
        if (! $pickup instanceof stdClass || ($pickup->delivery_type ?? null) !== 'supplier_pickup'
            || ! Log1HttpClient::validSupplierAsn($pickup->asn_number ?? null)
            || ! is_array($pickup->items ?? null) || (! is_bool($pickup->is_cold_chain ?? null) && isset($pickup->is_cold_chain))
        ) {
            $this->invalidResponse();
        }

        $supplier = $this->optionalObject($pickup->supplier ?? null);
        $destination = $this->optionalObject($pickup->destination ?? null);
        $callback = $this->optionalObject($pickup->status_callback ?? null);
        $status = $this->text($pickup->status ?? null);
        $supplierName = $this->text($supplier->name ?? null, nullable: true);
        $pickupAddress = $this->text($supplier->pickup_address ?? null, nullable: true);
        $pickupLocation = $this->text($supplier->pickup_location ?? null, nullable: true);
        $facility = $this->text($destination->facility ?? null, nullable: true);
        $arrivalDate = $this->date($pickup->expected_arrival_date ?? null);
        $coldChain = $pickup->is_cold_chain ?? null;

        return [
            'delivery_id' => $this->identifier($pickup->delivery_id ?? null),
            'delivery_type' => 'supplier_pickup',
            'asn_number' => $this->identifier($pickup->asn_number ?? null),
            'purchase_order_number' => $this->identifier($pickup->purchase_order_number ?? null),
            'status' => $status,
            'expected_arrival_date' => $arrivalDate,
            'carrier' => $this->text($pickup->carrier ?? null, nullable: true),
            'tracking_number' => $this->text($pickup->tracking_number ?? null, nullable: true),
            'supplier' => [
                'name' => $supplierName,
                'pickup_address' => $pickupAddress,
                'pickup_location' => $pickupLocation,
                'contact_name' => $this->text($supplier->contact_name ?? null, nullable: true),
                'contact_phone' => $this->text($supplier->contact_phone ?? null, nullable: true),
            ],
            'destination' => ['facility' => $facility],
            'is_cold_chain' => $coldChain,
            'status_callback' => ['path' => $this->text($callback->path ?? null, nullable: true)],
            'items' => array_map($this->item(...), $pickup->items),
            'scheduling_blockers' => array_values(array_filter([
                $status !== 'ready_for_pickup' ? 'HIMS has not marked this ASN ready for pickup.' : null,
                $supplierName === null ? 'Supplier information is missing.' : null,
                $pickupAddress === null || $pickupLocation === null ? 'Pickup address or location is missing.' : null,
                $facility === null ? 'Destination facility is missing.' : null,
                $arrivalDate === null ? 'Expected arrival date is missing.' : null,
                $pickup->items === [] ? 'Item information is missing.' : null,
                $coldChain === true ? 'Cold-chain vehicle suitability and handling must be verified.' : null,
                $coldChain === null ? 'Cold-chain requirements are unconfirmed.' : null,
            ])),
        ];
    }

    private function optionalObject(mixed $value): ?stdClass
    {
        if ($value !== null && ! $value instanceof stdClass) {
            $this->invalidResponse();
        }

        return $value;
    }

    /** @return array{sku: string, name: string, quantity: int|float, unit: string} */
    private function item(mixed $item): array
    {
        $quantity = $item->quantity ?? null;
        if (! $item instanceof stdClass || (! is_int($quantity) && ! is_float($quantity))
            || ! is_finite((float) $quantity) || $quantity <= 0
        ) {
            $this->invalidResponse();
        }

        return [
            'sku' => $this->identifier($item->sku ?? null),
            'name' => $this->text($item->name ?? null),
            'quantity' => $quantity,
            'unit' => $this->text($item->unit ?? null),
        ];
    }

    private function identifier(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            $this->invalidResponse();
        }

        return $value;
    }

    private function text(mixed $value, bool $nullable = false): ?string
    {
        if ($nullable && ($value === null || (is_string($value) && trim($value) === ''))) {
            return null;
        }

        if (! is_string($value) || trim($value) === '') {
            $this->invalidResponse();
        }

        return trim($value);
    }

    private function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            $this->invalidResponse();
        }

        return $value;
    }

    private function invalidResponse(): never
    {
        throw new Log1ApiException('SUPPLIER_PICKUP_API_INVALID_RESPONSE', 'HIMS returned invalid supplier pickup information.');
    }
}

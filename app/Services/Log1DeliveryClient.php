<?php

namespace App\Services;

use App\Exceptions\Log1ApiException;
use DateTimeZone;
use InvalidArgumentException;
use stdClass;

final class Log1DeliveryClient
{
    private const ENDPOINT = '/fleet/deliveries';

    private const DEFAULT_PAGE_SIZE = 25;

    private const MAX_PAGE_SIZE = 100;

    private const MAX_PAGES_PER_SCAN = 10;

    public function __construct(private readonly Log1HttpClient $httpClient) {}

    /**
     * @return array{data: list<array<string, mixed>>, current_page: int, per_page: int, total: int, last_page: int, from: ?int, to: ?int}
     */
    public function listDeliveries(mixed $page = 1, mixed $perPage = self::DEFAULT_PAGE_SIZE): array
    {
        if (! is_int($page) || $page < 1 || ! is_int($perPage) || $perPage < 1 || $perPage > self::MAX_PAGE_SIZE) {
            throw new InvalidArgumentException('LOG 1 pagination requires a positive integer page and a page size from 1 to 100.');
        }

        $payload = $this->httpClient->getJson(self::ENDPOINT, ['per_page' => $perPage, 'page' => $page]);
        if (! $payload instanceof stdClass || ! is_array($payload->data ?? null)
            || ($payload->current_page ?? null) !== $page || ($payload->per_page ?? null) !== $perPage
            || ! is_int($payload->total ?? null) || $payload->total < 0
            || ! property_exists($payload, 'from') || ! property_exists($payload, 'to')
        ) {
            $this->invalidResponse();
        }

        $lastPage = $payload->total === 0 ? 1 : intdiv($payload->total - 1, $perPage) + 1;
        $recordCount = count($payload->data);
        if (($payload->last_page ?? null) !== $lastPage || $recordCount > $perPage || $recordCount > $payload->total
            || ($recordCount > 0 && $page - 1 > intdiv($payload->total - $recordCount, $perPage))
            || ! $this->validPageRange($payload, $page, $perPage, $recordCount)
        ) {
            $this->invalidResponse();
        }

        $deliveries = array_map($this->normalizeDelivery(...), $payload->data);
        if (count(array_unique(array_column($deliveries, 'delivery_id'))) !== $recordCount) {
            $this->duplicateDelivery();
        }

        return [
            'data' => $deliveries,
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $payload->total,
            'last_page' => $lastPage,
            'from' => $payload->from,
            'to' => $payload->to,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function listAllDeliveries(mixed $perPage = self::DEFAULT_PAGE_SIZE, mixed $maxPages = self::MAX_PAGES_PER_SCAN): array
    {
        if (! is_int($maxPages) || $maxPages < 1 || $maxPages > self::MAX_PAGES_PER_SCAN) {
            throw new InvalidArgumentException('The LOG 1 delivery scan must be limited to between 1 and 10 pages.');
        }

        $deliveries = [];
        $total = null;
        for ($page = 1; $page <= $maxPages; $page++) {
            $response = $this->listDeliveries($page, $perPage);
            if ($response['last_page'] > $maxPages) {
                throw new Log1ApiException('DELIVERY_API_PAGE_LIMIT_EXCEEDED', 'The LOG 1 delivery list exceeds the configured page limit.');
            }
            if ($total !== null && $response['total'] !== $total) {
                throw new Log1ApiException('DELIVERY_API_PAGINATION_CHANGED', 'LOG 1 delivery pagination changed during retrieval.');
            }

            $total = $response['total'];
            foreach ($response['data'] as $delivery) {
                $key = 'delivery:'.$delivery['delivery_id'];
                if (isset($deliveries[$key])) {
                    $this->duplicateDelivery();
                }

                $deliveries[$key] = $delivery;
            }

            if ($page >= $response['last_page']) {
                break;
            }
        }

        return array_values($deliveries);
    }

    /** @return array<string, mixed> */
    public function getDelivery(mixed $deliveryId): array
    {
        if (! $this->validDeliveryId($deliveryId)) {
            throw new InvalidArgumentException('Invalid LOG 1 delivery ID.');
        }

        $payload = $this->httpClient->getJson(self::ENDPOINT.'/'.rawurlencode($deliveryId));
        $delivery = $payload instanceof stdClass ? ($payload->data ?? null) : null;
        if (! $delivery instanceof stdClass || ($delivery->delivery_id ?? null) !== $deliveryId) {
            $this->invalidResponse();
        }

        return $this->normalizeDelivery($delivery);
    }

    private function validPageRange(stdClass $payload, int $page, int $perPage, int $recordCount): bool
    {
        if ($recordCount === 0) {
            return $payload->from === null && $payload->to === null;
        }

        $offset = ($page - 1) * $perPage;

        return $payload->from === $offset + 1 && $payload->to === $offset + $recordCount;
    }

    public static function validDeliveryId(mixed $deliveryId): bool
    {
        return is_string($deliveryId)
            && preg_match('/\A[A-Za-z0-9._~-]{1,255}\z/', $deliveryId) === 1
            && ! in_array($deliveryId, ['.', '..'], true);
    }

    /** @return array<string, mixed> */
    private function normalizeDelivery(mixed $delivery): array
    {
        if (! $delivery instanceof stdClass || ! $this->validDeliveryId($delivery->delivery_id ?? null)
            || ! is_array($delivery->items ?? null)
        ) {
            $this->invalidResponse();
        }

        $status = $this->text($delivery->status ?? null);
        $supplyStatus = $this->text($delivery->supply_status ?? null);
        $acknowledgedAt = $delivery->acknowledged_at ?? null;
        $destination = $this->destination($delivery->destination ?? null);
        $deliveryMethod = $delivery->delivery_method ?? null;

        if ($deliveryMethod !== null && ! is_string($deliveryMethod)) {
            $this->invalidResponse();
        }

        $schedulingBlockers = [];
        if ($deliveryMethod === null || trim($deliveryMethod) === '') {
            $deliveryMethod = null;
            $schedulingBlockers[] = 'fleet_eligibility_unconfirmed';
        } elseif ($deliveryMethod !== 'fleet') {
            $schedulingBlockers[] = 'delivery_not_designated_for_fleet';
        }
        if ($destination['location'] === null || $destination['address'] === null) {
            $schedulingBlockers[] = 'destination_unresolved';
        }
        if ($status === 'department_acknowledged' || $supplyStatus === 'acknowledged' || $acknowledgedAt !== null) {
            $schedulingBlockers[] = 'delivery_acknowledged';
        } elseif ($status === 'picking' || $supplyStatus !== 'issued') {
            $schedulingBlockers[] = 'delivery_not_fully_issued';
        }

        return [
            'delivery_id' => $delivery->delivery_id,
            'status' => $status,
            'supply_status' => $supplyStatus,
            'department' => $this->text($delivery->department ?? null),
            'urgency' => $this->text($delivery->urgency ?? null),
            'required_date' => $this->date($delivery->required_date ?? null),
            'issued_at' => $this->timestamp($delivery->issued_at ?? null),
            'acknowledged_at' => $acknowledgedAt === null ? null : $this->timestamp($acknowledgedAt),
            'delivery_method' => $deliveryMethod,
            'pickup_contact' => $this->contact($delivery->pickup_contact ?? null),
            'destination' => $destination,
            'delivery_time_window' => $this->deliveryTimeWindow($delivery->delivery_time_window ?? null),
            'items' => array_map($this->item(...), $delivery->items),
            'scheduling_blockers' => $schedulingBlockers,
        ];
    }

    /** @return array{start: string, end: string, timezone: string}|null */
    private function deliveryTimeWindow(mixed $window): ?array
    {
        if ($window === null) {
            return null;
        }

        if (! $window instanceof stdClass) {
            $this->invalidResponse();
        }

        $start = $window->start ?? null;
        $end = $window->end ?? null;
        $timezone = $window->timezone ?? null;
        $timePattern = '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/';

        if (! is_string($start) || preg_match($timePattern, $start) !== 1
            || ! is_string($end) || preg_match($timePattern, $end) !== 1
            || ! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)
        ) {
            $this->invalidResponse();
        }

        return ['start' => $start, 'end' => $end, 'timezone' => $timezone];
    }

    /** @return array{department: ?string, location: ?string, address: ?string, contact: ?array} */
    private function destination(mixed $destination): array
    {
        if ($destination !== null && ! $destination instanceof stdClass) {
            $this->invalidResponse();
        }

        return [
            'department' => $this->text($destination->department ?? null, nullable: true),
            'location' => $this->text($destination->location ?? null, nullable: true),
            'address' => $this->text($destination->address ?? null, nullable: true),
            'contact' => $this->contact($destination->contact ?? null),
        ];
    }

    /** @return array{name: ?string, phone: ?string, role: ?string}|null */
    private function contact(mixed $contact): ?array
    {
        if ($contact === null) {
            return null;
        }

        if (! $contact instanceof stdClass) {
            $this->invalidResponse();
        }

        return [
            'name' => $this->text($contact->name ?? null, nullable: true),
            'phone' => $this->text($contact->phone ?? null, nullable: true),
            'role' => $this->text($contact->role ?? null, nullable: true),
        ];
    }

    /** @return array{sku: ?string, name: ?string, quantity: int|float, unit: ?string, pickup_location: ?string} */
    private function item(mixed $item): array
    {
        $quantity = $item->quantity ?? null;
        if (! $item instanceof stdClass || (! is_int($quantity) && ! is_float($quantity))
            || ! is_finite((float) $quantity) || $quantity <= 0
        ) {
            $this->invalidResponse();
        }

        return [
            'sku' => $this->text($item->sku ?? null),
            'name' => $this->text($item->name ?? null),
            'quantity' => $quantity,
            'unit' => $this->text($item->unit ?? null),
            'pickup_location' => $this->text($item->pickup_location ?? null, nullable: true),
        ];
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

    private function date(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $date)
            || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])
        ) {
            $this->invalidResponse();
        }

        return $value;
    }

    private function timestamp(mixed $value): string
    {
        if (! is_string($value)
            || ! preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/', $value, $matches)
        ) {
            $this->invalidResponse();
        }

        $this->date($matches[1]);

        return $value;
    }

    private function invalidResponse(): never
    {
        throw new Log1ApiException('DELIVERY_API_INVALID_RESPONSE', 'LOG 1 returned an invalid delivery response.');
    }

    private function duplicateDelivery(): never
    {
        throw new Log1ApiException('DELIVERY_API_DUPLICATE_ID', 'LOG 1 returned a duplicate delivery ID.');
    }
}

<?php

namespace App\Services;

use App\Exceptions\Log1ApiException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class SupplierPickupPoller
{
    public const LOCK_KEY = 'log2:supplier-pickups:poll-lock';

    private const STATE_KEY = 'log2:supplier-pickups:poll-state';

    public function __construct(private readonly SupplierPickupClient $client, private readonly HimsRequestBudget $budget) {}

    public static function due(): bool
    {
        $interval = config('services.log2.supplier_pickups.poll_interval_seconds');

        return config('services.log2.supplier_pickups.polling_enabled') === true
            && is_int($interval) && $interval >= 120 && $interval % 60 === 0
            && (intdiv(now()->timestamp, 60) - 1) % intdiv($interval, 60) === 0;
    }

    public function poll(): string
    {
        if (config('services.log2.supplier_pickups.polling_enabled') !== true) {
            return 'disabled';
        }

        try {
            return Cache::lock(self::LOCK_KEY, 120)->get(function (): string {
                if ($this->budget->retryAfterUntil() > now()->timestamp) {
                    return 'backoff';
                }

                return $this->scan();
            }) ?: 'overlapping';
        } catch (Throwable) {
            return 'monitoring_unavailable';
        }
    }

    /** @return array{enabled: bool, outcome: ?string, last_attempted_at: ?string, last_complete_at: ?string, last_complete_count: ?int, last_scan_count: ?int, last_error: ?string, duration_ms: ?int, retry_after_until: ?string} */
    public function status(): array
    {
        $state = [
            'enabled' => config('services.log2.supplier_pickups.polling_enabled') === true,
            'outcome' => null,
            'last_attempted_at' => null,
            'last_complete_at' => null,
            'last_complete_count' => null,
            'last_scan_count' => null,
            'last_error' => null,
            'duration_ms' => null,
            'retry_after_until' => null,
        ];

        try {
            $state = array_replace($state, Cache::get(self::STATE_KEY, []));
            $until = $this->budget->retryAfterUntil();
            if ($until > now()->timestamp) {
                $state['retry_after_until'] = gmdate(DATE_ATOM, $until);
            }
        } catch (Throwable) {
            $state['last_error'] = 'SUPPLIER_PICKUP_MONITORING_UNAVAILABLE';
        }

        return $state;
    }

    private function scan(): string
    {
        $startedAt = hrtime(true);
        $state = array_replace(Cache::get(self::STATE_KEY, []), [
            'last_attempted_at' => now()->utc()->toIso8601String(),
            'outcome' => 'running',
            'last_scan_count' => 0,
            'last_error' => null,
            'duration_ms' => null,
        ]);
        $this->save($state);

        $seen = [];
        $seenDeliveries = [];
        $total = null;
        try {
            $pageSize = config('services.log2.supplier_pickups.poll_page_size');
            $maxPages = config('services.log2.supplier_pickups.poll_max_pages');
            if (! is_int($pageSize) || $pageSize < 1 || $pageSize > 100 || ! is_int($maxPages) || $maxPages < 1 || $maxPages > 10) {
                throw new Log1ApiException('SUPPLIER_PICKUP_POLL_CONFIG_INVALID', 'Invalid supplier pickup polling limits.');
            }

            for ($pageNumber = 1; $pageNumber <= $maxPages; $pageNumber++) {
                $page = $this->client->listPickups($pageNumber, $pageSize, forPolling: true);
                if ($total !== null && $page['total'] !== $total) {
                    throw new Log1ApiException('SUPPLIER_PICKUP_SCAN_CHANGED', 'Supplier pickup totals changed during the scan.');
                }
                $total = $page['total'];

                foreach ($page['data'] as $pickup) {
                    $key = 'asn:'.$pickup['asn_number'];
                    if (isset($seen[$key])) {
                        throw new Log1ApiException('SUPPLIER_PICKUP_SCAN_DUPLICATE_ASN', 'Duplicate ASN during the supplier pickup scan.');
                    }
                    $deliveryKey = 'delivery:'.$pickup['delivery_id'];
                    if (isset($seenDeliveries[$deliveryKey])) {
                        throw new Log1ApiException('SUPPLIER_PICKUP_SCAN_DUPLICATE_DELIVERY', 'Duplicate delivery ID during the supplier pickup scan.');
                    }
                    $seen[$key] = true;
                    $seenDeliveries[$deliveryKey] = true;
                }

                if ($page['last_page'] > $maxPages) {
                    throw new Log1ApiException('SUPPLIER_PICKUP_SCAN_PAGE_LIMIT', 'Supplier pickup scan exceeds its page limit.');
                }
                if (count($seen) !== min($total, $pageNumber * $pageSize)) {
                    throw new Log1ApiException('SUPPLIER_PICKUP_SCAN_INCOMPLETE', 'Supplier pickup scan did not return the expected records.');
                }
                if ($pageNumber === $page['last_page']) {
                    break;
                }
            }

            $state['outcome'] = 'complete';
            $state['last_complete_at'] = now()->utc()->toIso8601String();
            $state['last_complete_count'] = count($seen);
        } catch (Throwable $error) {
            $state['outcome'] = $total === null ? 'failed' : 'incomplete';
            $state['last_error'] = $error instanceof Log1ApiException ? $error->errorCode : 'SUPPLIER_PICKUP_SCAN_FAILED';
        }

        $state['last_scan_count'] = count($seen);
        $state['duration_ms'] = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $this->save($state);

        return $state['outcome'];
    }

    /** @param array<string, int|string|null> $state */
    private function save(array $state): void
    {
        if (! Cache::forever(self::STATE_KEY, $state)) {
            throw new RuntimeException('Supplier pickup monitoring could not be saved.');
        }
    }
}

<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class FinanceExpenseContract
{
    public const FUEL_TYPES = ['DIESEL', 'PREMIUM_DIESEL', 'UNLEADED', 'PREMIUM_GASOLINE', 'SUPER_PREMIUM_GASOLINE', 'LPG'];

    public static function transactionId(mixed $namespace, string $fuelId): ?string
    {
        if (! is_string($namespace) || ! preg_match('/\A[a-z0-9][a-z0-9-]{0,31}\z/', $namespace)
            || ! preg_match('/\A[1-9][0-9]{0,19}\z/', $fuelId)) {
            return null;
        }

        return 'FLEET-'.strtoupper($namespace).'-FUEL-'.str_pad($fuelId, 6, '0', STR_PAD_LEFT);
    }

    public static function tin(mixed $value): ?string
    {
        if (! is_string($value)
            || ! preg_match('/\A(?:(\d{9})-?|(\d{3})-(\d{3})-(\d{3})-)(\d{3}|\d{5})\z/', $value, $matches)) {
            return null;
        }

        return ($matches[1] ?: $matches[2].$matches[3].$matches[4]).str_pad($matches[5], 5, '0', STR_PAD_LEFT);
    }

    public static function receipt(string $series, string $number): ?string
    {
        $combined = $series.$number;
        if (strlen($combined) > 50 || ! preg_match('~\A(?=.*[A-Za-z0-9])[A-Za-z0-9 ./-]+\z~', $combined)) {
            return null;
        }

        return strtoupper(str_replace([' ', '-'], '', $combined));
    }

    public static function documentClaim(array $details): ?string
    {
        $tin = self::tin($details['vendor_tin'] ?? null);
        $type = $details['receipt_type'] ?? null;
        $receipt = self::receipt($details['receipt_series'] ?? '', $details['receipt_number'] ?? '');

        return $tin !== null && $receipt !== null && in_array($type, ['SI', 'OR'], true)
            ? FinanceExpensePayload::digest(['tin' => $tin, 'type' => $type, 'receipt' => $receipt])
            : null;
    }

    public static function odometer(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A([0-9]{1,7})(?:\.0+)?\z/', $value, $matches)
            ? $matches[1] : null;
    }

    public static function fuelMatches(?string $fleet, mixed $receipt): bool
    {
        return in_array($receipt, match ($fleet) {
            'Diesel' => ['DIESEL', 'PREMIUM_DIESEL'],
            'Gasoline' => ['UNLEADED'],
            'Premium Gasoline' => ['PREMIUM_GASOLINE', 'SUPER_PREMIUM_GASOLINE'],
            'LPG' => ['LPG'],
            default => [],
        }, true);
    }

    public static function dateIsCurrent(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $value <= CarbonImmutable::today('Asia/Manila')->toDateString();
    }

    public static function withinLength(mixed $value, int $max, bool $required = false): bool
    {
        return $value === null ? ! $required : is_string($value)
            && (! $required || trim($value) !== '') && mb_strlen($value) <= $max;
    }
}

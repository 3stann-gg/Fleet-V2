<?php

namespace App\Support;

use App\Models\FinanceExpense;
use App\Models\FinanceExpenseEvidenceVersion;
use App\Models\FuelLog;
use App\Models\User;
use App\Services\FinanceExpenseReceipts;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use SensitiveParameter;

final class FinanceExpensePayload
{
    public const CONTRACT_VERSION = 3;

    public static function sourceDigest(FuelLog $fuelLog): string
    {
        $fuelLog->loadMissing(['vehicle:id,plate_number', 'driver:id,first_name,last_name']);

        return self::digest([
            'fields' => $fuelLog->only(['id', 'fuel_number', 'vehicle_id', 'driver_id', 'fuel_amount', 'cost_per_liter',
                'cost', 'odometer', 'date', 'refuel_time', 'fuel_type', 'fuel_station', 'receipt_number', 'payment_method', 'notes']),
            'plate_number' => $fuelLog->vehicle?->plate_number,
            'driver_name' => self::driverName($fuelLog),
        ]);
    }

    public static function build(
        FinanceExpense $expense,
        FuelLog $fuelLog,
        FinanceExpenseEvidenceVersion $version,
        User $validator,
        DateTimeInterface $validatedAt,
    ): array {
        $details = $version->details;
        $fuelLog->loadMissing(['vehicle:id,plate_number', 'driver:id,first_name,last_name']);

        return [
            'fleet_transaction_id' => $expense->fleet_transaction_id,
            'revision' => $expense->accepted_revision + 1,
            'cost_center_code' => $expense->cost_center_code,
            'budget_category' => $expense->budget_category,
            'transaction_date' => $details['receipt_date'],
            'vendor_name' => $details['vendor_name'],
            'vendor_tin' => FinanceExpenseContract::tin($details['vendor_tin']),
            'receipt_type' => $details['receipt_type'],
            'receipt_number' => ($details['receipt_series'] ?? '').$details['receipt_number'],
            'vehicle_id' => (string) $fuelLog->vehicle_id,
            'plate_number' => $fuelLog->vehicle?->plate_number,
            'driver_name' => self::driverName($fuelLog),
            'odometer_reading' => FinanceExpenseContract::odometer($fuelLog->odometer),
            'fuel_type' => $details['finance_fuel_type'],
            'quantity_liters' => $details['quantity_liters'],
            'unit_price' => $details['unit_price'],
            'vat_treatment' => $details['vat_treatment'],
            'vatable_sales' => $details['vatable_sales'],
            'vat_amount' => $details['vat_amount'],
            'vat_exempt_sales' => $details['vat_exempt_sales'],
            'zero_rated_sales' => $details['zero_rated_sales'],
            'total_amount' => $details['total_amount'],
            'payment_method' => 'VENDOR_CREDIT',
            'payment_reference' => $details['payment_reference'] ?? null,
            'evidence' => [
                ...(FinanceExpenseReceipts::inlineEnabled() ? [] : ['url' => null]),
                'sha256' => $version->receipt_sha256,
                'file_name' => basename($version->receipt_path),
            ],
            'submitted_by' => null,
            'validated_by' => (string) $validator->getKey(),
            'validated_at' => DateTimeImmutable::createFromInterface($validatedAt)->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            'notes' => $details['notes'] ?? null,
        ];
    }

    public static function semanticDigest(#[SensitiveParameter] array $payload): string
    {
        unset($payload['evidence']['url'], $payload['evidence']['content_base64']);
        if (isset($payload['validated_at'])) {
            $payload['validated_at'] = (new DateTimeImmutable($payload['validated_at']))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        }

        return self::digest($payload);
    }

    public static function digest(#[SensitiveParameter] array $payload): string
    {
        ksort($payload, SORT_STRING);
        foreach ($payload as &$value) {
            if (is_array($value)) {
                ksort($value, SORT_STRING);
            }
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function driverName(FuelLog $fuelLog): ?string
    {
        return $fuelLog->driver
            ? trim($fuelLog->driver->first_name.' '.$fuelLog->driver->last_name)
            : null;
    }
}

<?php

namespace App\Support;

final class FinanceExpenseAmounts
{
    public const SCALES = [
        'quantity_liters' => 3, 'unit_price' => 4, 'vatable_sales' => 2, 'vat_amount' => 2,
        'vat_exempt_sales' => 2, 'zero_rated_sales' => 2, 'total_amount' => 2,
    ];

    public const TREATMENTS = ['VATABLE', 'VAT_EXEMPT', 'ZERO_RATED', 'NON_VAT', 'MIXED'];

    public static function normalize(mixed $value, int $scale): ?string
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{1,10}(?:\.[0-9]{1,'.$scale.'})?\z/', $value)) {
            return null;
        }

        [$integer, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return (ltrim($integer, '0') ?: '0').'.'.str_pad($fraction, $scale, '0');
    }

    public static function blockers(array $details, string $operationalCost): array
    {
        $amounts = [];
        foreach (self::SCALES as $field => $scale) {
            $amounts[$field] = self::normalize($details[$field] ?? null, $scale);
        }
        if (in_array(null, $amounts, true)) {
            return ['receipt_amounts_incomplete'];
        }
        if (! extension_loaded('bcmath')) {
            return ['decimal_arithmetic_unavailable'];
        }

        $total = $amounts['total_amount'];
        $blockers = [];
        foreach (['quantity_liters', 'unit_price', 'total_amount'] as $field) {
            if (bccomp($amounts[$field], '0', self::SCALES[$field]) <= 0) {
                $blockers[] = 'nonpositive_receipt_amount';
                break;
            }
        }

        $gross = bcadd(bcadd($amounts['vatable_sales'], $amounts['vat_amount'], 2),
            bcadd($amounts['vat_exempt_sales'], $amounts['zero_rated_sales'], 2), 2);
        if ($gross !== $total) {
            $blockers[] = 'vat_breakdown_mismatch';
        }
        $product = bcmul($amounts['quantity_liters'], $amounts['unit_price'], 7);
        if (! self::withinTolerance($product, $total, 7)) {
            $blockers[] = 'pump_total_mismatch';
        }
        if ($total !== self::normalize($operationalCost, 2)) {
            $blockers[] = 'operational_cost_mismatch';
        }

        $treatment = $details['vat_treatment'] ?? null;
        $sales = array_keys(array_filter(
            array_intersect_key($amounts, array_flip(['vatable_sales', 'vat_exempt_sales', 'zero_rated_sales'])),
            static fn (string $amount): bool => $amount !== '0.00',
        ));
        $validBuckets = match ($treatment) {
            'VATABLE' => $sales === ['vatable_sales'],
            'NON_VAT', 'VAT_EXEMPT' => $sales === ['vat_exempt_sales'],
            'ZERO_RATED' => $sales === ['zero_rated_sales'],
            'MIXED' => count($sales) >= 2,
            default => false,
        };
        if (! $validBuckets || (in_array($treatment, ['NON_VAT', 'VAT_EXEMPT', 'ZERO_RATED'], true) && $amounts['vat_amount'] !== '0.00')) {
            $blockers[] = 'invalid_vat_buckets';
        }
        if (($amounts['vatable_sales'] !== '0.00' || $amounts['vat_amount'] !== '0.00')
            && ! self::withinTolerance(bcmul($amounts['vatable_sales'], '0.12', 4), $amounts['vat_amount'], 4)) {
            $blockers[] = 'vat_amount_mismatch';
        }

        return $blockers;
    }

    private static function withinTolerance(string $expected, string $actual, int $scale): bool
    {
        $difference = ltrim(bcsub($expected, $actual, $scale), '-');

        return bccomp($difference, '0.05', $scale) <= 0;
    }
}

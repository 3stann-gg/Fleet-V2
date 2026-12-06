<?php

use App\Support\FinanceExpenseAmounts;

function financeExpenseTaxFixture(array $changes = []): array
{
    return array_replace([
        'quantity_liters' => '1.000', 'unit_price' => '112.0000',
        'vat_treatment' => 'VATABLE', 'vatable_sales' => '100.00', 'vat_amount' => '12.00',
        'vat_exempt_sales' => '0.00', 'zero_rated_sales' => '0.00', 'total_amount' => '112.00',
    ], $changes);
}

it('preserves exact receipt decimal strings', function () {
    expect(FinanceExpenseAmounts::normalize('01.002', 3))->toBe('1.002')
        ->and(FinanceExpenseAmounts::normalize('112.0001', 4))->toBe('112.0001')
        ->and(FinanceExpenseAmounts::normalize('01.2', 2))->toBe('1.20')
        ->and(FinanceExpenseAmounts::blockers(financeExpenseTaxFixture(), '112.00'))->toBe([]);
});

it('rejects invalid decimal tokens', function (mixed $value) {
    expect(FinanceExpenseAmounts::normalize($value, 3))->toBeNull();
})->with([1.001, 5, '1e2', '1.1234', '-1.00', '1,000.00', '1.', null]);

it('compares the unrounded pump amount at the five-cent boundary', function (string $price, bool $held) {
    $blockers = FinanceExpenseAmounts::blockers(financeExpenseTaxFixture(['unit_price' => $price]), '112.00');
    expect(in_array('pump_total_mismatch', $blockers, true))->toBe($held);
})->with([['112.0500', false], ['112.0501', true], ['111.9500', false], ['111.9499', true]]);

it('compares unrounded VAT at the five-cent boundary', function (string $sales, string $vat, string $gross, bool $held) {
    $blockers = FinanceExpenseAmounts::blockers(financeExpenseTaxFixture([
        'vatable_sales' => $sales, 'vat_amount' => $vat, 'total_amount' => $gross, 'unit_price' => $gross,
    ]), $gross);
    expect(in_array('vat_amount_mismatch', $blockers, true))->toBe($held);
})->with([['100.00', '12.05', '112.05', false], ['99.99', '12.05', '112.04', true], ['100.00', '11.95', '111.95', false]]);

it('separates documented zero from missing VAT and holds unsupported classification', function () {
    $exempt = financeExpenseTaxFixture(['vat_treatment' => 'NON_VAT', 'vatable_sales' => '0.00', 'vat_amount' => '0.00', 'vat_exempt_sales' => '112.00']);
    expect(FinanceExpenseAmounts::blockers($exempt, '112.00'))->toBe([])
        ->and(FinanceExpenseAmounts::blockers(array_replace($exempt, ['vat_treatment' => 'VAT_EXEMPT']), '112.00'))->toBe([])
        ->and(FinanceExpenseAmounts::blockers(array_replace($exempt, ['vat_amount' => null]), '112.00'))->toBe(['receipt_amounts_incomplete'])
        ->and(FinanceExpenseAmounts::blockers(array_replace($exempt, ['vat_treatment' => 'ZERO_RATED']), '112.00'))->toContain('invalid_vat_buckets')
        ->and(FinanceExpenseAmounts::blockers(financeExpenseTaxFixture(['vat_exempt_sales' => '1.00']), '111.99'))
        ->toContain('vat_breakdown_mismatch', 'invalid_vat_buckets', 'operational_cost_mismatch');
});

it('validates zero-rated sales and counts sales buckets separately from VAT', function () {
    $zero = financeExpenseTaxFixture([
        'vat_treatment' => 'ZERO_RATED', 'vatable_sales' => '0.00', 'vat_amount' => '0.00', 'zero_rated_sales' => '112.00',
    ]);
    $mixed = financeExpenseTaxFixture([
        'vat_treatment' => 'MIXED', 'vatable_sales' => '50.00', 'vat_amount' => '6.00', 'vat_exempt_sales' => '56.00',
    ]);
    expect(FinanceExpenseAmounts::blockers($zero, '112.00'))->toBe([])
        ->and(FinanceExpenseAmounts::blockers($mixed, '112.00'))->toBe([])
        ->and(FinanceExpenseAmounts::blockers(financeExpenseTaxFixture(['vat_treatment' => 'MIXED']), '112.00'))->toContain('invalid_vat_buckets')
        ->and(FinanceExpenseAmounts::blockers(array_replace($mixed, ['vat_amount' => '6.06']), '112.00'))->toContain('vat_amount_mismatch');
});

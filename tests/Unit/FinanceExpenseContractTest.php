<?php

use App\Support\FinanceExpenseContract as Contract;
use App\Support\FinanceExpenseStatus as Status;
use App\Support\FinanceExpenseStatusProjection;
use Carbon\CarbonImmutable;

it('makes a stable bounded transaction identity with a distinct namespace', function () {
    expect(Contract::transactionId('prod', '123'))->toBe('FLEET-PROD-FUEL-000123')
        ->and(Contract::transactionId('test', '123'))->not->toBe(Contract::transactionId('prod', '123'))
        ->and(Contract::transactionId(str_repeat('a', 32), str_repeat('9', 20)))->toHaveLength(64)
        ->and(Contract::transactionId(str_repeat('a', 33), '1'))->toBeNull()
        ->and(Contract::transactionId('prod/test', '1'))->toBeNull();
});

it('preserves leading zeroes while canonicalizing only approved TIN and receipt formats', function () {
    expect(Contract::tin('000-123-456-001'))->toBe('00012345600001')
        ->and(Contract::tin('00012345600001'))->toBe('00012345600001')
        ->and(Contract::tin('000-123-456-00001'))->toBe('00012345600001')
        ->and(Contract::tin('000-123/456-001'))->toBeNull()
        ->and(Contract::tin('0001234560001'))->toBeNull()
        ->and(Contract::tin(123456001))->toBeNull()
        ->and(Contract::receipt('si-a-', '000 12'))->toBe('SIA00012')
        ->and(Contract::receipt('A', str_repeat('1', 50)))->toBeNull();
});

it('checks hospital dates and exact whole-kilometer representations', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06T16:00:00Z'));
    try {
        expect(Contract::dateIsCurrent('2026-12-07'))->toBeTrue()
            ->and(Contract::dateIsCurrent('2026-12-08'))->toBeFalse()
            ->and(Contract::dateIsCurrent('2026-02-30'))->toBeFalse();
    } finally {
        CarbonImmutable::setTestNow();
    }
    expect(Contract::odometer('045210.00'))->toBe('045210')
        ->and(Contract::odometer('9999999'))->toBe('9999999')
        ->and(Contract::odometer('10000000'))->toBeNull()
        ->and(Contract::odometer('45210.01'))->toBeNull()
        ->and(Contract::odometer('-1'))->toBeNull()
        ->and(Contract::odometer(null))->toBeNull();
});

it('requires a receipt fuel classification compatible with the operational fuel type', function () {
    expect(Contract::fuelMatches('Diesel', 'DIESEL'))->toBeTrue()
        ->and(Contract::fuelMatches('Diesel', 'PREMIUM_DIESEL'))->toBeTrue()
        ->and(Contract::fuelMatches('Gasoline', 'UNLEADED'))->toBeTrue()
        ->and(Contract::fuelMatches('Gasoline', null))->toBeFalse()
        ->and(Contract::fuelMatches('Gasoline', 'LPG'))->toBeFalse()
        ->and(Contract::fuelMatches('Premium Gasoline', 'SUPER_PREMIUM_GASOLINE'))->toBeTrue()
        ->and(Contract::fuelMatches('LPG', 'LPG'))->toBeTrue()
        ->and(Contract::fuelMatches('Diesel', 'DIESEL_PLUS'))->toBeFalse();
});

it('keeps proposed provider state axes separate and ignores stale sequence numbers', function () {
    $advance = FinanceExpenseStatusProjection::advance(...);
    $when = '2026-12-05T10:00:00Z';
    $state = $advance(['delivery_state' => 'local_only'], Status::Approved, 3, $when);
    $state = $advance($state, Status::Posted, 4, $when);
    $state = $advance($state, Status::VoucherCreated, 5, $when);
    expect($state)->not->toHaveKey('payment_state')
        ->and($state['delivery_state'])->toBe('local_only')
        ->and($advance($state, Status::Returned, 2, $when))->toBe($state);
    $state = $advance($state, Status::Paid, 6, $when);
    $state = $advance($state, Status::Reversed, 7, $when);
    expect($state['payment_state'])->toBe('PAID')->and($state['reversal_state'])->toBe('REVERSED');
});

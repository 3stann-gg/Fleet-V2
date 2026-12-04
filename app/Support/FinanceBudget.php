<?php

namespace App\Support;

use App\Exceptions\FinanceIntegrationException;
use DateTimeImmutable;

final readonly class FinanceBudget
{
    private function __construct(
        public string $identifier,
        public string $costCenter,
        public ?string $department,
        public int $fiscalYear,
        public ?string $category,
        public string $currency,
        public ?string $approvalStatus,
        public ?string $allocated,
        public ?string $spent,
        public ?string $committed,
        public ?string $remaining,
        public ?string $available,
        public ?DateTimeImmutable $asOf,
    ) {}

    public function formatAmount(?string $amount): string
    {
        if ($amount === null) {
            return 'Not provided';
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = preg_replace('/\B(?=(?:[0-9]{3})+\z)/', ',', $whole);
        $fraction = str_pad(rtrim($fraction, '0'), 2, '0');

        return "{$this->currency} {$whole}.{$fraction}";
    }

    /**
     * Accept Fleet's internal fields after provider-specific mapping.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function fromNormalized(array $fields): self
    {
        $identifier = self::optionalText($fields['identifier'] ?? null);
        $costCenter = $fields['costCenter'] ?? null;
        $fiscalYear = $fields['fiscalYear'] ?? null;
        $currency = $fields['currency'] ?? null;
        $asOf = $fields['asOf'] ?? null;

        if ($identifier === null
            || ! is_string($costCenter) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $costCenter) !== 1
            || ! is_int($fiscalYear) || $fiscalYear < 1000 || $fiscalYear > 9999
            || ! is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1
            || ($asOf !== null && ! $asOf instanceof DateTimeImmutable)) {
            self::invalid();
        }

        return new self(
            $identifier,
            $costCenter,
            self::optionalText($fields['department'] ?? null),
            $fiscalYear,
            self::optionalText($fields['category'] ?? null),
            $currency,
            self::optionalText($fields['approvalStatus'] ?? null),
            self::amount($fields['allocated'] ?? null),
            self::amount($fields['spent'] ?? null),
            self::amount($fields['committed'] ?? null),
            self::amount($fields['remaining'] ?? null),
            self::amount($fields['available'] ?? null),
            $asOf,
        );
    }

    private static function optionalText(mixed $value): ?string
    {
        if ($value !== null && (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255)) {
            self::invalid();
        }

        return $value;
    }

    private static function amount(mixed $value): ?string
    {
        if ($value !== null && (! is_string($value) || preg_match('/\A-?[0-9]+(?:\.[0-9]{1,4})?\z/', $value) !== 1)) {
            self::invalid();
        }

        return $value;
    }

    private static function invalid(): never
    {
        throw new FinanceIntegrationException('invalid_budget', 'Finance budget data is invalid.');
    }
}

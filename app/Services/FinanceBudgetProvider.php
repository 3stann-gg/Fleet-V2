<?php

namespace App\Services;

use App\Exceptions\FinanceIntegrationException;
use App\Support\FinanceBudget;
use DateTimeImmutable;
use SensitiveParameter;
use stdClass;

final class FinanceBudgetProvider
{
    private const FIELDS = [
        'budget_id' => 'identifier',
        'cost_center_code' => 'costCenter',
        'department' => 'department',
        'fiscal_year' => 'fiscalYear',
        'budget_category' => 'category',
        'allocated_budget' => 'allocated',
        'spent_amount' => 'spent',
        'committed_amount' => 'committed',
        'remaining_balance' => 'remaining',
        'available_budget' => 'available',
        'currency' => 'currency',
        'approval_status' => 'approvalStatus',
        'last_updated_at' => 'asOf',
    ];

    public function __construct(private readonly FinanceHttpClient $client) {}

    /** @return list<FinanceBudget> */
    public function listForYear(int $year): array
    {
        $response = $this->client->getBudgetJson($year);
        if (! $response instanceof stdClass || array_keys(get_object_vars($response)) !== ['data'] || ! is_array($response->data)) {
            $this->invalid();
        }

        $budgets = [];
        foreach ($response->data as $row) {
            $budget = $this->map($row, $year);
            if (isset($budgets[$budget->identifier])) {
                $this->invalid();
            }

            $budgets[$budget->identifier] = $budget;
        }

        return array_values($budgets);
    }

    private function map(#[SensitiveParameter] mixed $row, int $year): FinanceBudget
    {
        if (! $row instanceof stdClass || array_diff_key(self::FIELDS, get_object_vars($row)) !== []
            || $row->cost_center_code !== FinanceHttpClient::PILOT_COST_CENTER
            || ($row->fiscal_year !== (string) $year && $row->fiscal_year !== $year)
            || $row->currency !== 'PHP' || $row->approval_status !== 'Approved') {
            $this->invalid();
        }

        $fields = [];
        foreach (self::FIELDS as $providerField => $normalizedField) {
            $fields[$normalizedField] = $row->{$providerField};
        }

        $identifier = $fields['identifier'];
        if (is_int($identifier) && $identifier > 0) {
            $identifier = (string) $identifier;
        }
        if (! is_string($identifier) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $identifier) !== 1) {
            $this->invalid();
        }

        foreach (['allocated', 'spent', 'committed', 'remaining', 'available'] as $field) {
            if (! is_string($fields[$field]) || preg_match('/\A-?[0-9]+\.[0-9]{4}\z/', $fields[$field]) !== 1) {
                $this->invalid();
            }
        }

        $fields['identifier'] = $identifier;
        $fields['fiscalYear'] = $year;
        $fields['asOf'] = $this->providerTimestamp($fields['asOf']);

        try {
            return FinanceBudget::fromNormalized($fields);
        } catch (FinanceIntegrationException) {
            $this->invalid();
        }
    }

    private function providerTimestamp(#[SensitiveParameter] mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || preg_match(
            '/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/',
            $value,
        ) !== 1) {
            $this->invalid();
        }

        try {
            $timestamp = new DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            $this->invalid();
        }

        if (DateTimeImmutable::getLastErrors() !== false) {
            $this->invalid();
        }

        return $timestamp;
    }

    private function invalid(): never
    {
        throw new FinanceIntegrationException('invalid_response', 'Finance returned an invalid budget response.');
    }
}

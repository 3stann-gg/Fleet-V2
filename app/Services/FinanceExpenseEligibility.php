<?php

namespace App\Services;

use App\Models\FinanceExpense;
use App\Models\FinanceExpenseEvidenceVersion;
use App\Models\FuelLog;
use App\Support\FinanceExpenseAmounts;
use App\Support\FinanceExpenseContract;
use App\Support\FinanceExpensePayload;

final class FinanceExpenseEligibility
{
    public const MESSAGES = [
        'receipt_missing' => 'Save a draft with receipt evidence.',
        'vendor_unverified' => 'Record the verified vendor and branch reference.',
        'invoice_ineligible' => 'Only verified external fuel invoices qualify.',
        'settlement_ineligible' => 'Document that the invoice is unpaid.',
        'purchase_authorization_missing' => 'Record the purchase authorization.',
        'procurement_screening_missing' => 'Record a current local check that excludes Procurement purchase orders.',
        'unsupported_payment_method' => 'The pilot requires a Company Account transaction verified as vendor credit.',
        'receipt_unverified' => 'The receipt remains quarantined until an approved scanner verifies it.',
        'capstone_policy_unavailable' => 'Antivirus scanning was not performed. This evidence requires the approved limited document policy and ready receipt storage.',
        'invalid_cost_center' => 'The invoice must belong to FLEET-01 and the Fuel category.',
        'receipt_amounts_incomplete' => 'Record all receipt amounts, including documented zeroes.',
        'decimal_arithmetic_unavailable' => 'Exact decimal validation is unavailable.',
        'nonpositive_receipt_amount' => 'Quantity, unit price, and invoice total must be positive.',
        'vat_breakdown_mismatch' => 'The VAT breakdown must add up to the invoice total.',
        'pump_total_mismatch' => 'Quantity times unit price differs from gross by more than PHP 0.05.',
        'operational_cost_mismatch' => 'The verified invoice total differs from the recorded Fleet cost.',
        'vat_amount_mismatch' => 'VAT differs from 12% of vatable sales by more than PHP 0.05.',
        'invalid_vat_buckets' => 'The receipt sales and VAT amounts do not match the declared VAT treatment.',
        'receipt_refuel_date_mismatch' => 'Explain why the receipt date differs from the Fleet refuel date.',
        'invalid_transaction_identity' => 'Check the registered Fleet instance and permanent transaction reference.',
        'invalid_receipt_fields' => 'Review the receipt date, vendor, receipt reference, and optional text limits.',
        'invalid_vehicle_fields' => 'Check the vehicle reference, plate and driver field limits, and whole-kilometer odometer.',
        'fuel_type_unverified' => 'Choose the Finance fuel classification supported by the receipt and the Fleet fuel type.',
        'receipt_integrity_failed' => 'The stored receipt is missing or no longer matches its checksum.',
        'local_document_match' => 'A local fuel record has a matching receipt reference and a conflicting payment classification.',
        'source_changed' => 'The fuel record changed. Review it and save a new evidence version.',
        'validation_required' => 'A separate authorized validator must review this evidence version.',
        'receipt_over_provider_limit' => 'Finance receipt evidence is limited to 10,000,000 bytes.',
        'receipt_over_inline_limit' => 'Inline receipts are limited to 5 MiB (5,242,880 bytes). Prepare a compliant evidence version and have it revalidated.',
    ];

    public function __construct(private readonly FinanceExpenseReceipts $receipts) {}

    public function blockers(FuelLog $fuelLog, ?FinanceExpense $expense, ?FinanceExpenseEvidenceVersion $evidence): array
    {
        if ($expense === null || $evidence === null) {
            return ['receipt_missing'];
        }

        $details = $evidence->details;
        $documentAccepted = $this->receipts->documentAccepted($evidence);
        $fuelLog->loadMissing(['vehicle:id,plate_number', 'driver:id,first_name,last_name']);
        $checks = [
            'vendor_unverified' => empty($details['vendor_branch_reference']),
            'invoice_ineligible' => ($details['invoice_type'] ?? null) !== 'external' || $fuelLog->vehicle_id === null,
            'settlement_ineligible' => ($details['settlement_status'] ?? null) !== 'unpaid' || empty($details['settlement_reference']),
            'purchase_authorization_missing' => empty($details['purchase_reference']),
            'procurement_screening_missing' => ($details['procurement_status'] ?? null) !== 'clear'
                || empty($details['procurement_reference']) || $evidence->screened_at === null
                || $evidence->screened_at->lt(now()->subHours(config('finance_expenses.screening_max_age_hours'))),
            'unsupported_payment_method' => $fuelLog->payment_method !== 'Company Account',
            'receipt_unverified' => $evidence->scan_state !== 'unscanned' && ! $documentAccepted,
            'capstone_policy_unavailable' => $evidence->scan_state === 'unscanned' && ! $documentAccepted,
            'receipt_over_inline_limit' => FinanceExpenseReceipts::inlineEnabled()
                && $evidence->receipt_size > FinanceExpenseReceipts::INLINE_MAX_BYTES,
            'invalid_cost_center' => $expense->cost_center_code !== 'FLEET-01' || $expense->budget_category !== 'Fuel',
            'invalid_transaction_identity' => $expense->instance_namespace !== config('finance_expenses.instance_namespace')
                || ! preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $expense->fleet_transaction_id),
            'invalid_receipt_fields' => ! FinanceExpenseContract::dateIsCurrent($details['receipt_date'] ?? null)
                || FinanceExpenseContract::documentClaim($details) === null
                || ! FinanceExpenseContract::withinLength($details['vendor_name'] ?? null, 150, true)
                || ! FinanceExpenseContract::withinLength($details['payment_reference'] ?? null, 100)
                || ! FinanceExpenseContract::withinLength($details['notes'] ?? null, 500),
            'receipt_refuel_date_mismatch' => ($details['receipt_date'] ?? null) !== $fuelLog->date?->format('Y-m-d')
                && empty($details['receipt_date_explanation']),
            'invalid_vehicle_fields' => ! FinanceExpenseContract::withinLength((string) $fuelLog->vehicle_id, 50, true)
                || ! FinanceExpenseContract::withinLength($fuelLog->vehicle?->plate_number, 20)
                || ! FinanceExpenseContract::withinLength(FinanceExpensePayload::driverName($fuelLog), 150)
                || FinanceExpenseContract::odometer($fuelLog->odometer) === null,
            'fuel_type_unverified' => ! FinanceExpenseContract::fuelMatches($fuelLog->fuel_type, $details['finance_fuel_type'] ?? null),
            'receipt_integrity_failed' => $documentAccepted && $this->receipts->verifiedBytes($evidence) === null,
            'local_document_match' => $this->hasLocalDocumentMatch($fuelLog, $details),
            'source_changed' => ! hash_equals($evidence->source_digest, FinanceExpensePayload::sourceDigest($fuelLog)),
        ];

        return [...array_keys(array_filter($checks)), ...FinanceExpenseAmounts::blockers($details, (string) $fuelLog->cost)];
    }

    public function providerBlockers(?FinanceExpenseEvidenceVersion $evidence): array
    {
        return ! FinanceExpenseReceipts::inlineEnabled() && $evidence !== null && $evidence->receipt_size > FinanceExpenseReceipts::PROVIDER_MAX_BYTES
            ? ['receipt_over_provider_limit']
            : [];
    }

    private function hasLocalDocumentMatch(FuelLog $fuelLog, array $details): bool
    {
        $receipt = FinanceExpenseContract::receipt($details['receipt_series'] ?? '', $details['receipt_number'] ?? '');
        if ($receipt === null) {
            return false;
        }

        return FuelLog::query()->whereKeyNot($fuelLog->getKey())
            ->whereIn('payment_method', ['Fleet Card', 'Cash', 'Other'])
            ->whereNotNull('receipt_number')
            ->whereRaw("UPPER(REPLACE(REPLACE(receipt_number, ' ', ''), '-', '')) = ?", [$receipt])
            ->exists();
    }
}

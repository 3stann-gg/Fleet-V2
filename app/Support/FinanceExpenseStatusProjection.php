<?php

namespace App\Support;

final class FinanceExpenseStatusProjection
{
    public static function advance(array $current, FinanceExpenseStatus $status, int $sequence, string $occurredAt): array
    {
        if ($sequence < 1 || $sequence <= ($current['provider_sequence'] ?? 0)) {
            return $current;
        }

        $updates = match ($status) {
            FinanceExpenseStatus::Submitted, FinanceExpenseStatus::UnderReview, FinanceExpenseStatus::Returned,
            FinanceExpenseStatus::Rejected, FinanceExpenseStatus::Approved => ['review_state' => $status->value],
            FinanceExpenseStatus::Posted => ['posting_state' => $status->value],
            FinanceExpenseStatus::VoucherCreated => ['voucher_state' => $status->value],
            FinanceExpenseStatus::Paid => ['payment_state' => $status->value],
            FinanceExpenseStatus::Cancelled => ['cancellation_state' => $status->value],
            FinanceExpenseStatus::Reversed => ['reversal_state' => $status->value],
        };

        return array_replace($current, $updates, [
            'provider_sequence' => $sequence,
            'provider_occurred_at' => $occurredAt,
        ]);
    }
}

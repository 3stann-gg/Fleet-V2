<?php

namespace App\Models;

use App\Support\FinanceExpenseStatus;

class FinanceExpenseEvent extends ImmutableFinanceExpenseRecord
{
    protected $fillable = [
        'finance_expense_evidence_version_id', 'actor_id', 'type', 'provider_sequence',
        'provider_status', 'provider_occurred_at', 'provider_reference', 'operation_id', 'result_code', 'wire_digest',
    ];

    protected function casts(): array
    {
        return ['provider_occurred_at' => 'immutable_datetime', 'provider_status' => FinanceExpenseStatus::class];
    }
}

<?php

namespace App\Models;

class FinanceExpenseRequest extends ImmutableFinanceExpenseRecord
{
    protected $hidden = ['snapshot'];

    protected $fillable = [
        'finance_expense_evidence_version_id', 'revision', 'snapshot', 'payload_sha256',
        'validated_by', 'validated_at', 'contract_version',
    ];

    protected function casts(): array
    {
        return ['snapshot' => 'encrypted:array', 'validated_at' => 'immutable_datetime'];
    }

    public function hasDistinctSubmitter(User $submitter): bool
    {
        return $submitter->exists && (string) $submitter->getKey() !== (string) $this->validated_by;
    }
}

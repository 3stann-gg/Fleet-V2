<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class FinanceExpenseOperation extends Model
{
    use HasUuids;

    protected $fillable = [
        'finance_expense_id', 'finance_expense_evidence_version_id', 'revision', 'kind', 'payload',
        'semantic_digest', 'receipt_claim', 'actor_id', 'state', 'attempts', 'lookups', 'retry_at',
        'result_code', 'existing_reference',
    ];

    protected $hidden = ['payload', 'semantic_digest', 'receipt_claim'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'retry_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $operation): void {
            if ($operation->isDirty(['id', 'finance_expense_id', 'finance_expense_evidence_version_id',
                'revision', 'kind', 'payload', 'semantic_digest', 'receipt_claim', 'actor_id'])) {
                throw new LogicException('Finance expense intent is immutable.');
            }
        });
        static::deleting(static fn () => throw new LogicException('Finance expense intent is retained.'));
    }

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(FinanceExpenseEvidenceVersion::class, 'finance_expense_evidence_version_id');
    }
}

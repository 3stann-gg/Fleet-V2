<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class FinanceExpense extends Model
{
    protected $fillable = [
        'source_fuel_log_id', 'fuel_number', 'instance_namespace', 'fleet_transaction_id',
        'document_claim', 'canonical_document_claim', 'cost_center_code', 'budget_category',
    ];

    protected $hidden = ['document_claim', 'canonical_document_claim', 'provider_observation'];

    protected function casts(): array
    {
        return ['provider_observation' => 'encrypted:array', 'accepted_revision' => 'integer', 'provider_sequence' => 'integer'];
    }

    public function operations(): HasMany
    {
        return $this->hasMany(FinanceExpenseOperation::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $expense): void {
            if ($expense->isDirty($expense->getFillable())) {
                throw new LogicException('Finance expense identity is immutable.');
            }
        });
        static::deleting(static fn () => throw new LogicException('Finance expense history is retained.'));
    }

    public function evidenceVersions(): HasMany
    {
        return $this->hasMany(FinanceExpenseEvidenceVersion::class);
    }

    public function currentEvidence(): HasOne
    {
        return $this->hasOne(FinanceExpenseEvidenceVersion::class)->latestOfMany('version');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(FinanceExpenseRequest::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(FinanceExpenseEvent::class);
    }

    public function providerEvents(): HasMany
    {
        return $this->events()->whereNotNull('provider_sequence')->orderBy('provider_sequence');
    }

    /**
     * Whether Finance holds, or is about to receive, this expense, so its source fuel record must not
     * change. That is the case while a write is ready, dispatching or awaiting reconciliation, and
     * while Finance holds an accepted revision it has not returned for correction. Before the first
     * submission, after Finance returns the expense, and after Finance definitively refused the first
     * write, the source stays editable; the source_changed eligibility check then requires new evidence.
     */
    public function locksSourceFuelLog(): bool
    {
        if ($this->operations()->whereIn('state', ['ready', 'dispatching', 'reconciliation_required'])->exists()) {
            return true;
        }

        return $this->accepted_revision > 0 && ($this->provider_observation['status'] ?? null) !== 'RETURNED';
    }
}

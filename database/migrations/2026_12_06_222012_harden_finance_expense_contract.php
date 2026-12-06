<?php

use App\Models\FinanceExpense;
use App\Support\FinanceExpenseContract;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $updates = $this->legacyUpdates();

        Schema::table('finance_expenses', function (Blueprint $table): void {
            $table->char('canonical_document_claim', 64)->nullable()->unique('finance_expense_canonical_claim_unique');
            $table->string('legacy_fleet_transaction_id', 128)->nullable();
            $table->string('cancellation_state', 24)->nullable();
            $table->string('reversal_state', 24)->nullable();
        });
        Schema::table('finance_expense_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('contract_version')->default(1);
        });

        DB::transaction(function () use ($updates): void {
            foreach ($updates as $id => $attributes) {
                DB::table('finance_expenses')->where('id', $id)->update($attributes);
            }
        });
    }

    public function down(): void
    {
        if (DB::table('finance_expenses')->whereNotNull('provider_reference')->exists()
            || DB::table('finance_expense_events')->whereNotNull('provider_sequence')->exists()
            || DB::table('finance_expense_requests')->whereNotNull('submitted_by')->exists()) {
            throw new RuntimeException('Finance contract rollback requires review of provider history.');
        }

        DB::table('finance_expenses')->whereNotNull('legacy_fleet_transaction_id')
            ->update(['fleet_transaction_id' => DB::raw('legacy_fleet_transaction_id')]);

        Schema::table('finance_expense_requests', function (Blueprint $table): void {
            $table->dropColumn('contract_version');
        });
        Schema::table('finance_expenses', function (Blueprint $table): void {
            $table->dropUnique('finance_expense_canonical_claim_unique');
            $table->dropColumn(['canonical_document_claim', 'legacy_fleet_transaction_id', 'cancellation_state', 'reversal_state']);
        });
    }

    private function legacyUpdates(): array
    {
        $updates = [];
        $claims = [];
        $identities = [];
        foreach (FinanceExpense::query()->with('currentEvidence')->lazyById() as $expense) {
            $identity = $expense->fleet_transaction_id;
            $claim = FinanceExpenseContract::documentClaim($expense->currentEvidence?->details ?? []);
            if ($claim === null || isset($claims[$claim])) {
                throw new RuntimeException('Resolve incomplete or duplicate legacy receipt identities before migrating.');
            }

            $attributes = ['canonical_document_claim' => $claim];
            if (! preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $identity)) {
                $newIdentity = FinanceExpenseContract::transactionId($expense->instance_namespace, (string) $expense->source_fuel_log_id);
                $expectedLegacy = 'fleet:'.$expense->instance_namespace.':fuel-log:'.$expense->source_fuel_log_id;
                if ($newIdentity === null || $identity !== $expectedLegacy
                    || $expense->delivery_state !== 'local_only' || $expense->provider_reference !== null
                    || $expense->provider_sequence !== null || $expense->provider_occurred_at !== null
                    || $expense->review_state !== null || $expense->posting_state !== null
                    || $expense->voucher_state !== null || $expense->payment_state !== null
                    || $expense->providerEvents()->exists()
                    || $expense->requests()->where(fn ($query) => $query->whereNotNull('submitted_by')->orWhereNotNull('submitted_at'))->exists()) {
                    throw new RuntimeException('A legacy Finance identity requires manual review.');
                }
                $attributes['legacy_fleet_transaction_id'] = $identity;
                $attributes['fleet_transaction_id'] = $newIdentity;
                $identity = $newIdentity;
            }
            if (isset($identities[strtoupper($identity)])) {
                throw new RuntimeException('Legacy expense identities would collide.');
            }
            $claims[$claim] = true;
            $identities[strtoupper($identity)] = true;
            $updates[$expense->id] = $attributes;
        }

        return $updates;
    }
};

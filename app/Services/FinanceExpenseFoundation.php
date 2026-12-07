<?php

namespace App\Services;

use App\Models\FinanceExpense;
use App\Models\FinanceExpenseEvidenceVersion;
use App\Models\FinanceExpenseRequest;
use App\Models\FuelLog;
use App\Models\User;
use App\Policies\FinanceExpensePolicy;
use App\Support\FinanceExpenseAmounts;
use App\Support\FinanceExpenseContract;
use App\Support\FinanceExpensePayload;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

final class FinanceExpenseFoundation
{
    public function __construct(
        private readonly FinanceExpensePolicy $policy,
        private readonly FinanceExpenseEligibility $eligibility,
        private readonly FinanceExpenseReceipts $receipts,
    ) {}

    public function prepare(FuelLog $fuelLog, User $actor, #[SensitiveParameter] array $details, #[SensitiveParameter] ?UploadedFile $file): void
    {
        abort_unless($this->policy->prepare($actor, $fuelLog), 403);
        $acknowledged = ($details['capstone_policy_acknowledged'] ?? false) === true;
        unset($details['capstone_policy_acknowledged']);
        if ($this->receipts->capstoneEnabled()) {
            if (! $acknowledged) {
                throw ValidationException::withMessages(['receipt' => 'Acknowledge the limited document policy before saving evidence.']);
            }
            $details['capstone_policy_acknowledged'] = true;
        }
        $namespace = config('finance_expenses.instance_namespace');
        $identity = FinanceExpenseContract::transactionId($namespace, (string) $fuelLog->getKey());
        if ($identity === null) {
            throw ValidationException::withMessages(['expense' => 'Configure the registered Fleet instance before preparing evidence.']);
        }

        $expectedVersion = isset($details['expected_evidence_version_id']) ? (int) $details['expected_evidence_version_id'] : null;
        unset($details['expected_evidence_version_id']);
        $details['normalized_tin'] = FinanceExpenseContract::tin($details['vendor_tin']);
        $details['normalized_receipt'] = FinanceExpenseContract::receipt($details['receipt_series'] ?? '', $details['receipt_number']);
        $documentClaim = FinanceExpenseContract::documentClaim($details);
        if ($documentClaim === null) {
            throw ValidationException::withMessages(['receipt' => 'Review the vendor TIN, receipt classification, and combined 50-character receipt reference.']);
        }
        foreach (FinanceExpenseAmounts::SCALES as $field => $scale) {
            $details[$field] = FinanceExpenseAmounts::normalize($details[$field] ?? null, $scale);
        }
        $upload = $file ? $this->receipts->stage($file) : null;
        $uploaded = $upload['metadata'] ?? null;
        $databaseBytes = $upload['bytes'] ?? null;

        try {
            DB::transaction(function () use ($fuelLog, $actor, $details, $documentClaim, $namespace, $identity, $uploaded, $expectedVersion, $databaseBytes): void {
                $locked = FuelLog::query()->lockForUpdate()->findOrFail($fuelLog->getKey());
                abort_unless($this->policy->prepare($actor, $locked), 403);

                $expense = FinanceExpense::query()->firstOrCreate(['source_fuel_log_id' => $locked->id], [
                    'fuel_number' => $locked->fuel_number, 'instance_namespace' => $namespace,
                    'fleet_transaction_id' => $identity,
                    'document_claim' => $documentClaim, 'canonical_document_claim' => $documentClaim,
                    'cost_center_code' => 'FLEET-01', 'budget_category' => 'Fuel',
                ]);
                $expense = FinanceExpense::query()->lockForUpdate()->findOrFail($expense->id);
                $prior = $expense->currentEvidence()->first();
                $correction = $expense->accepted_revision > 0;
                if ($expense->instance_namespace !== $namespace || $expense->fleet_transaction_id !== $identity
                    || (! $correction && $expense->canonical_document_claim !== $documentClaim)
                    || ! $this->canEdit($expense)) {
                    throw ValidationException::withMessages(['receipt' => 'The Finance expense cannot be edited in its current state.']);
                }

                $this->reserveClaim($expense, $documentClaim);
                if ($correction) {
                    $accepted = $expense->operations()->where('revision', $expense->accepted_revision)
                        ->whereIn('kind', ['submit', 'correct'])->where('state', 'accepted')->firstOrFail();
                    $this->releaseOtherClaims($expense, [$accepted->receipt_claim, $documentClaim]);
                }
                if ($prior?->id !== $expectedVersion) {
                    throw ValidationException::withMessages(['expense' => 'Reload the current evidence version before saving.']);
                }
                $receipt = $uploaded ?? $prior?->only(['receipt_path', 'receipt_sha256', 'receipt_mime', 'receipt_size', 'scan_state']);
                if ($receipt === null) {
                    throw ValidationException::withMessages(['receipt' => 'Attach the original receipt to prepare this expense.']);
                }
                if ($uploaded !== null && $uploaded['scan_state'] === 'unscanned'
                    && FinanceExpenseEvidenceVersion::query()->useWritePdo()
                        ->where('receipt_sha256', $uploaded['receipt_sha256'])
                        ->whereNotIn('scan_state', ['clean', 'unscanned'])->exists()) {
                    throw ValidationException::withMessages(['receipt' => 'This file cannot be accepted under the limited document policy.']);
                }

                $screenedAt = null;
                if (($details['procurement_status'] ?? null) === 'clear' && ! empty($details['procurement_reference'])) {
                    $screenedAt = ($prior?->details['procurement_reference'] ?? null) === $details['procurement_reference']
                        ? $prior->screened_at : now();
                }
                $version = $expense->evidenceVersions()->create($receipt + [
                    'version' => ($prior?->version ?? 0) + 1, 'details' => $details,
                    'source_digest' => FinanceExpensePayload::sourceDigest($locked), 'prepared_by' => $actor->id,
                    'screened_at' => $screenedAt,
                ]);
                if ($databaseBytes !== null) {
                    $this->receipts->persistDatabaseUpload($version, $databaseBytes);
                }
                $expense->events()->create([
                    'finance_expense_evidence_version_id' => $version->id, 'actor_id' => $actor->id, 'type' => 'prepared',
                ]);
            });
        } catch (Throwable $failure) {
            if ($uploaded !== null && $databaseBytes === null) {
                $this->discardUnreferencedReceipt($uploaded['receipt_path']);
            }
            if ($failure instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['receipt' => 'This vendor receipt is already claimed by a Fleet expense.']);
            }
            throw $failure;
        }
    }

    public function validate(FuelLog $fuelLog, User $actor, int $versionId, bool $acknowledged = false): void
    {
        DB::transaction(function () use ($fuelLog, $actor, $versionId, $acknowledged): void {
            $locked = FuelLog::query()->lockForUpdate()->findOrFail($fuelLog->id);
            abort_unless($this->policy->validate($actor, $locked), 403);
            $expense = $this->find($locked);
            $version = $expense?->currentEvidence;
            if ($version === null || $version->id !== $versionId || ! $this->canValidateVersion($expense, $version)) {
                throw ValidationException::withMessages(['expense' => 'Reload the current evidence version before validating.']);
            }
            if ((int) $version->prepared_by === (int) $actor->id) {
                abort(403, 'A separate pilot validator must review the evidence.');
            }
            if ($version->scan_state === 'unscanned' && ! $acknowledged) {
                throw ValidationException::withMessages(['receipt' => 'Acknowledge that antivirus scanning was not performed.']);
            }

            $blockers = $this->eligibility->blockers($locked, $expense, $version);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['expense' => array_map(
                    static fn (string $code): string => FinanceExpenseEligibility::MESSAGES[$code],
                    $blockers,
                )]);
            }
            if ($this->validation($expense, $version) !== null) {
                return;
            }

            $validatedAt = now();
            if (($version->details['receipt_date'] ?? '') > $validatedAt->setTimezone('Asia/Manila')->toDateString()) {
                throw ValidationException::withMessages(['expense' => 'Validation cannot precede the receipt date.']);
            }
            $snapshot = FinanceExpensePayload::build($expense, $locked, $version, $actor, $validatedAt);
            $expense->requests()->create([
                'finance_expense_evidence_version_id' => $version->id, 'revision' => $snapshot['revision'],
                'snapshot' => $snapshot, 'payload_sha256' => FinanceExpensePayload::digest($snapshot),
                'validated_by' => $actor->id, 'validated_at' => $validatedAt,
                'contract_version' => FinanceExpensePayload::CONTRACT_VERSION,
            ]);
            $expense->events()->create([
                'finance_expense_evidence_version_id' => $version->id, 'actor_id' => $actor->id, 'type' => 'locally_validated',
            ]);
        });
    }

    public function find(FuelLog $fuelLog): ?FinanceExpense
    {
        return FinanceExpense::query()->with('currentEvidence')->where('source_fuel_log_id', $fuelLog->id)->first();
    }

    public function validation(FinanceExpense $expense, FinanceExpenseEvidenceVersion $version): ?FinanceExpenseRequest
    {
        return $expense->requests()->where('finance_expense_evidence_version_id', $version->id)
            ->where('revision', $expense->accepted_revision + 1)
            ->where('contract_version', FinanceExpensePayload::CONTRACT_VERSION)->first();
    }

    public function canEdit(FinanceExpense $expense): bool
    {
        return ($expense->accepted_revision === 0 || ($expense->provider_observation['status'] ?? null) === 'RETURNED')
            && ! $expense->operations()->where(fn ($query) => $query->where('state', '!=', 'accepted')
                ->orWhere('revision', '>', $expense->accepted_revision))->exists();
    }

    public function canValidateVersion(FinanceExpense $expense, FinanceExpenseEvidenceVersion $version): bool
    {
        return $this->canEdit($expense)
            && ($expense->accepted_revision === 0 || $expense->operations()->where('state', 'accepted')
                ->where('finance_expense_evidence_version_id', $version->id)->doesntExist());
    }

    public function reserveClaim(FinanceExpense $expense, string $claim): void
    {
        $claims = DB::table('finance_expense_receipt_claims');
        if ((int) $claims->where('document_key', $claim)->value('finance_expense_id') !== $expense->id) {
            DB::table('finance_expense_receipt_claims')->insert(['document_key' => $claim, 'finance_expense_id' => $expense->id]);
        }
    }

    public function releaseOtherClaims(FinanceExpense $expense, array $keep): void
    {
        DB::table('finance_expense_receipt_claims')->where('finance_expense_id', $expense->id)->whereNotIn('document_key', $keep)->delete();
    }

    private function discardUnreferencedReceipt(string $path): void
    {
        try {
            $referenced = FinanceExpenseEvidenceVersion::query()->useWritePdo()->where('receipt_path', $path)->exists();
        } catch (Throwable) {
            logger()->warning('Finance receipt cleanup deferred because its database reference could not be checked.');

            return;
        }
        if (! $referenced) {
            $this->receipts->discard($path);
        }
    }
}

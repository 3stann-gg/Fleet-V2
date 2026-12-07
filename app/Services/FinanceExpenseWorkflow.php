<?php

namespace App\Services;

use App\Models\FinanceExpense;
use App\Models\FinanceExpenseOperation;
use App\Models\FuelLog;
use App\Models\User;
use App\Policies\FinanceExpensePolicy;
use App\Support\FinanceExpenseContract;
use App\Support\FinanceExpensePayload;
use App\Support\FinanceExpenseResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class FinanceExpenseWorkflow
{
    private const MAX_ATTEMPTS = 2;

    private const MAX_LOOKUPS = 4;

    private const CLAIM_SECONDS = 120;

    public function __construct(
        private readonly FinanceExpensePolicy $policy,
        private readonly FinanceExpenseFoundation $foundation,
        private readonly FinanceExpenseEligibility $eligibility,
        private readonly FinanceExpenseHttpClient $client,
        private readonly FinanceExpenseEvidenceDelivery $delivery,
        private readonly FinanceExpenseReceipts $receipts,
    ) {}

    public function canRead(): bool
    {
        return config('finance_expenses.status_read_enabled') === true && $this->client->configured();
    }

    public function canWrite(): bool
    {
        return config('finance_expenses.write_enabled') === true && config('finance_expenses.readiness_verified') === true
            && $this->canRead() && (FinanceExpenseReceipts::inlineEnabled() ? $this->receipts->inlineReady() : $this->delivery->enabled());
    }

    public function confirm(FuelLog $fuelLog, User $actor, int $version, int $revision): void
    {
        abort_unless($this->policy->submit($actor, $fuelLog) && $this->canWrite(), 403);
        $operation = DB::transaction(function () use ($fuelLog, $actor, $version, $revision): FinanceExpenseOperation {
            $source = FuelLog::query()->lockForUpdate()->findOrFail($fuelLog->id);
            abort_unless($this->policy->submit($actor, $source), 403);
            $expense = $this->lockedExpense($source);
            $evidence = $expense->currentEvidence;
            if ($evidence?->id !== $version || $revision !== $expense->accepted_revision + 1 || ! $this->foundation->canValidateVersion($expense, $evidence)) {
                $this->invalid('Reload the expense and confirm the currently validated evidence.');
            }
            $validation = $this->foundation->validation($expense, $evidence);
            if (! $validation || ! $validation->hasDistinctSubmitter($actor)) {
                $this->invalid('A separate validator must approve this evidence before submission.');
            }
            $blockers = [...$this->eligibility->blockers($source, $expense, $evidence), ...$this->eligibility->providerBlockers($evidence)];
            if ($blockers !== [] || ! hash_equals($validation->payload_sha256, FinanceExpensePayload::digest($validation->snapshot))) {
                $this->invalid('The validated evidence is no longer eligible for submission. Review the eligibility messages.');
            }

            $claim = FinanceExpenseContract::documentClaim($evidence->details);
            if ((int) DB::table('finance_expense_receipt_claims')->where('document_key', $claim)->value('finance_expense_id') !== $expense->id) {
                $this->invalid('The receipt claim is no longer reserved for this expense.');
            }

            $payload = $validation->snapshot;
            $payload['submitted_by'] = (string) $actor->id;
            unset($payload['evidence']['url']);
            $operation = $expense->operations()->create([
                'finance_expense_evidence_version_id' => $version,
                'revision' => $revision, 'kind' => $revision === 1 ? 'submit' : 'correct',
                'payload' => $payload, 'semantic_digest' => FinanceExpensePayload::semanticDigest($payload),
                'receipt_claim' => $claim, 'actor_id' => $actor->id, 'state' => 'ready',
            ]);
            $this->event($expense, $operation, 'intent_confirmed');

            return $this->claim($expense, $operation);
        });
        $this->dispatch($operation);
    }

    public function cancel(FuelLog $fuelLog, User $actor, int $revision, #[SensitiveParameter] string $reason): void
    {
        abort_unless($this->policy->requestChange($actor, $fuelLog) && $this->canWrite(), 403);
        $expense = $this->foundation->find($fuelLog);
        if ($expense === null || $expense->accepted_revision !== $revision) {
            $this->invalid('Reload the current Finance revision before cancelling.');
        }
        $acceptedCancel = $expense->operations()->where('kind', 'cancel')->where('revision', $revision)->where('state', 'accepted')->first();
        if ($acceptedCancel !== null && $acceptedCancel->payload['reason'] === $reason) {
            return;
        }
        $detail = $this->client->detail($expense->fleet_transaction_id);
        if ($detail['code'] !== 'ok' || $detail['data']['current_revision'] !== $revision
            || ! in_array($detail['data']['status'], ['SUBMITTED', 'RETURNED'], true)
            || ! $this->observe($expense->id, $detail['data'])) {
            $this->invalid('Finance could not confirm that this revision can be cancelled.');
        }

        $operation = DB::transaction(function () use ($fuelLog, $actor, $revision, $reason): FinanceExpenseOperation {
            $expense = $this->lockedExpense($fuelLog);
            abort_unless($this->policy->requestChange($actor, $fuelLog), 403);
            if ($expense->accepted_revision !== $revision || ! in_array($expense->provider_observation['status'], ['SUBMITTED', 'RETURNED'], true)
                || $expense->operations()->where('state', '!=', 'accepted')->exists()) {
                $this->invalid('An expense change is already pending or Finance no longer permits cancellation.');
            }
            $payload = ['revision' => $revision, 'reason' => $reason];
            $operation = $expense->operations()->create([
                'revision' => $revision, 'kind' => 'cancel', 'payload' => $payload,
                'semantic_digest' => FinanceExpensePayload::semanticDigest($payload), 'actor_id' => $actor->id, 'state' => 'ready',
            ]);
            $this->event($expense, $operation, 'intent_confirmed');

            return $this->claim($expense, $operation);
        });
        $this->dispatch($operation);
    }

    public function refresh(FuelLog $fuelLog, User $actor): void
    {
        abort_unless($this->policy->viewStatus($actor, $fuelLog) && $this->canRead(), 403);
        $expense = $this->foundation->find($fuelLog);
        if (! $expense || ! $expense->operations()->exists()) {
            $this->invalid('There is no Finance submission to refresh.');
        }

        $operation = $expense->operations()->whereIn('state', ['dispatching', 'reconciliation_required'])->latest()->first();
        if ($operation !== null) {
            $this->reconcile($expense, $operation, $fuelLog, $actor, false);

            return;
        }
        $result = $this->client->detail($expense->fleet_transaction_id);
        if ($result['code'] !== 'ok' || ! $this->observe($expense->id, $result['data'])) {
            $this->storeContractChange($expense, $result);
            $this->invalid('Finance could not verify the current expense status.');
        }
    }

    public function retry(FuelLog $fuelLog, User $actor, bool $evidenceReviewed): void
    {
        $expense = $this->foundation->find($fuelLog);
        $operation = $expense?->operations()->whereIn('state', ['reconciliation_required', 'dispatching'])->latest()->first();
        abort_unless($operation !== null && $this->canRetry($fuelLog, $actor, $operation), 403);
        if ($operation->result_code === 'evidence_checksum_mismatch' && ! $evidenceReviewed) {
            $this->invalid('Confirm that you investigated the checksum mismatch and corrected the receipt delivery problem.');
        }
        $this->reconcile($expense, $operation, $fuelLog, $actor, true);
    }

    public function canRetry(FuelLog $fuelLog, User $actor, FinanceExpenseOperation $operation): bool
    {
        return $this->canWrite() && $operation->actor_id === $actor->id
            && (! FinanceExpenseReceipts::inlineEnabled()
                || ! in_array($operation->result_code, ['evidence_invalid', 'evidence_checksum_mismatch', 'request_too_large'], true))
            && ($operation->kind === 'cancel' ? $this->policy->requestChange($actor, $fuelLog) : $this->policy->submit($actor, $fuelLog));
    }

    private function claim(FinanceExpense $expense, FinanceExpenseOperation $operation): FinanceExpenseOperation
    {
        $operation->update([
            'state' => 'dispatching', 'attempts' => $operation->attempts + 1, 'retry_at' => now()->addSeconds(self::CLAIM_SECONDS),
        ]);
        $expense->forceFill(['delivery_state' => 'dispatching'])->save();
        $this->event($expense, $operation, 'dispatch_claimed');

        return $operation;
    }

    private function dispatch(FinanceExpenseOperation $operation): void
    {
        $payload = $operation->payload;
        $result = ['code' => 'unavailable'];
        if ($this->canWrite() && $this->dispatchAuthorized($operation) && hash_equals($operation->semantic_digest, FinanceExpensePayload::semanticDigest($payload))) {
            if ($operation->kind !== 'cancel') {
                $payload = $this->withDispatchEvidence($operation, $payload);
            }

            if ($payload !== null) {
                $body = $this->client->encodeWrite($operation->kind, $payload);
                unset($payload);
                if ($body === null) {
                    $this->finishDispatch($operation, ['code' => 'request_too_large']);

                    return;
                }
                if (! $this->recordDispatch($operation, hash('sha256', $body))) {
                    return;
                }
                $id = FinanceExpense::query()->findOrFail($operation->finance_expense_id)->fleet_transaction_id;
                $result = $this->client->write($operation->kind, $id, $body);
                unset($body);
                if ($result['code'] === 'ok' && $this->matchesOperation($operation, $result['data'])
                    && $this->observe($operation->finance_expense_id, $result['data'])) {
                    return;
                }
                if ($result['code'] === 'ok') {
                    $result = ['code' => 'ambiguous'];
                }
            }
        }

        $this->finishDispatch($operation, $result);
    }

    private function withDispatchEvidence(FinanceExpenseOperation $operation, #[SensitiveParameter] array $payload): ?array
    {
        unset($payload['evidence']['url'], $payload['evidence']['content_base64']);
        if (! FinanceExpenseReceipts::inlineEnabled()) {
            $url = $this->delivery->signedUrl($operation);
            if ($url === null || $this->expiry($url) - now()->timestamp < 900) {
                return null;
            }
            $payload['evidence']['url'] = $url;

            return $payload;
        }

        $evidence = $operation->evidence;
        if ($evidence === null || $evidence->finance_expense_id !== $operation->finance_expense_id
            || $evidence->receipt_sha256 !== ($payload['evidence']['sha256'] ?? null)
            || basename($evidence->receipt_path) !== ($payload['evidence']['file_name'] ?? null)) {
            return null;
        }
        $bytes = $this->receipts->verifiedBytes($evidence, provider: true);
        if ($bytes === null) {
            return null;
        }
        $encoded = base64_encode($bytes);
        if (strlen($encoded) > FinanceExpenseReceipts::INLINE_BASE64_MAX_BYTES) {
            return null;
        }
        $payload['evidence']['content_base64'] = $encoded;

        return $payload;
    }

    private function expiry(#[SensitiveParameter] string $url): int
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);

        return (int) ($parameters['expires'] ?? 0);
    }

    private function dispatchAuthorized(FinanceExpenseOperation $operation): bool
    {
        $expense = FinanceExpense::query()->with('currentEvidence')->findOrFail($operation->finance_expense_id);
        $actor = User::find($operation->actor_id);
        $source = FuelLog::find($expense->source_fuel_log_id);
        if ($actor === null || $source === null) {
            return false;
        }
        if ($operation->kind === 'cancel') {
            return $this->policy->requestChange($actor, $source);
        }

        return $this->policy->submit($actor, $source)
            && $expense->currentEvidence?->id === $operation->finance_expense_evidence_version_id
            && $this->eligibility->blockers($source, $expense, $expense->currentEvidence) === []
            && $this->eligibility->providerBlockers($expense->currentEvidence) === [];
    }

    private function recordDispatch(FinanceExpenseOperation $claimed, string $wireDigest): bool
    {
        return DB::transaction(function () use ($claimed, $wireDigest): bool {
            $expense = FinanceExpense::query()->lockForUpdate()->findOrFail($claimed->finance_expense_id);
            $operation = $expense->operations()->findOrFail($claimed->id);
            if ($operation->state !== 'dispatching' || $operation->attempts !== $claimed->attempts || ! $operation->retry_at?->isFuture()) {
                return false;
            }
            $this->event($expense, $operation, 'dispatch_started', wireDigest: $wireDigest);

            return true;
        });
    }

    private function finishDispatch(FinanceExpenseOperation $claimed, array $result): void
    {
        DB::transaction(function () use ($claimed, $result): void {
            $expense = FinanceExpense::query()->lockForUpdate()->findOrFail($claimed->finance_expense_id);
            $operation = $expense->operations()->findOrFail($claimed->id);
            if ($operation->state !== 'dispatching' || $operation->attempts !== $claimed->attempts) {
                return;
            }
            $code = $result['code'];
            $state = in_array($code, ['duplicate_receipt', 'validation_failed', 'payment_method_not_supported',
                'unauthenticated', 'forbidden'], true) ? 'failed' : 'reconciliation_required';
            $operation->update([
                'state' => $state, 'result_code' => $code, 'retry_at' => now()->addSeconds($result['wait'] ?? 0),
                'existing_reference' => $result['existing_reference'] ?? null,
            ]);
            $expense->forceFill(['delivery_state' => $state])->save();
            $this->event($expense, $operation, $state, $code);
            $this->storeContractChange($expense, $result);
        });
    }

    private function reconcile(FinanceExpense $expense, FinanceExpenseOperation $current, FuelLog $fuelLog, User $actor, bool $allowResend): void
    {
        $claimed = DB::transaction(function () use ($expense, $current): ?FinanceExpenseOperation {
            $locked = FinanceExpense::query()->lockForUpdate()->findOrFail($expense->id);
            $operation = $locked->operations()->findOrFail($current->id);
            if (! in_array($operation->state, ['dispatching', 'reconciliation_required'], true)
                || $operation->lookups >= self::MAX_LOOKUPS || $operation->retry_at?->isFuture()) {
                return null;
            }
            $operation->update(['state' => 'reconciliation_required', 'lookups' => $operation->lookups + 1,
                'retry_at' => now()->addSeconds(self::CLAIM_SECONDS)]);
            $locked->forceFill(['delivery_state' => 'reconciliation_required'])->save();
            $this->event($locked, $operation, 'lookup_started');

            return $operation;
        });
        if ($claimed === null) {
            $this->invalid('Wait for the current Finance operation or ask Finance to reconcile it if the lookup limit was reached.');
        }

        $lookup = $this->client->detail($expense->fleet_transaction_id);
        $observed = $lookup['code'] === 'ok' && $this->observe($expense->id, $lookup['data']);
        $this->storeContractChange($expense, $lookup);
        $resend = DB::transaction(function () use ($expense, $claimed, $lookup, $observed, $allowResend, $fuelLog, $actor): ?FinanceExpenseOperation {
            $locked = FinanceExpense::query()->lockForUpdate()->findOrFail($expense->id);
            $operation = $locked->operations()->findOrFail($claimed->id);
            if ($operation->state !== 'reconciliation_required' || $operation->lookups !== $claimed->lookups
                || $operation->attempts !== $claimed->attempts) {
                return null;
            }
            $retry = $operation->result_code !== 'idempotency_conflict'
                && ($operation->kind === 'submit' ? $lookup['code'] === 'not_found'
                    : $observed && $this->confirmedAbsent($locked, $operation, $lookup['data']));
            $operation->update(['retry_at' => now()->addSeconds($lookup['wait'] ?? 0)]);
            $this->event($locked, $operation, 'lookup_completed', $lookup['code']);

            return $allowResend && $retry && $operation->attempts < self::MAX_ATTEMPTS
                && $this->canRetry($fuelLog, $actor, $operation) ? $this->claim($locked, $operation) : null;
        });
        if ($resend !== null) {
            $this->dispatch($resend);
        }
    }

    private function confirmedAbsent(FinanceExpense $expense, FinanceExpenseOperation $operation, array $detail): bool
    {
        if ($expense->provider_sequence !== end($detail['status_history'])['sequence']) {
            return false;
        }

        return $operation->kind === 'correct'
            ? $detail['current_revision'] === $operation->revision - 1 && $detail['status'] === 'RETURNED'
            : $detail['current_revision'] === $operation->revision && in_array($detail['status'], ['SUBMITTED', 'RETURNED'], true);
    }

    public function observe(int $expenseId, #[SensitiveParameter] array $data): bool
    {
        return DB::transaction(function () use ($expenseId, $data): bool {
            $expense = FinanceExpense::query()->lockForUpdate()->findOrFail($expenseId);
            $prior = $expense->provider_observation;
            if ($expense->fleet_transaction_id !== $data['fleet_transaction_id']
                || ($expense->provider_reference !== null && $expense->provider_reference !== $data['finance_reference'])) {
                return false;
            }

            $revision = $data['current_revision'];
            $latest = end($data['status_history']);
            if ($revision < $expense->accepted_revision || $latest['sequence'] < ($expense->provider_sequence ?? 0)) {
                return true;
            }
            if ($latest['sequence'] === $expense->provider_sequence) {
                return $prior === $data;
            }
            if ($prior !== null && ($data['updated_at'] < $prior['updated_at']
                || array_slice($data['status_history'], 0, count($prior['status_history'])) !== $prior['status_history'])) {
                return false;
            }
            if ($prior !== null && in_array($prior['status'], ['CANCELLED', 'REJECTED'], true)
                && ($prior['status'] !== $data['status'] || $revision !== $expense->accepted_revision)) {
                return false;
            }

            $accepted = $expense->operations()->whereIn('kind', ['submit', 'correct'])->where('revision', '<=', $revision)
                ->get()->keyBy('revision');
            foreach ($data['revisions'] as $number => $item) {
                $operation = $accepted->get($number);
                $previous = $prior['revisions'][$number] ?? null;
                if ($operation === null || ! $operation->attempts || $operation->state === 'failed'
                    || $operation->result_code === 'idempotency_conflict'
                    || ($operation->payload['evidence']['sha256'] ?? null) !== $item['evidence_sha256']
                    || ($previous !== null && ($previous['payload_fingerprint'] !== $item['payload_fingerprint']
                        || $previous['accepted_at'] !== $item['accepted_at']))) {
                    return false;
                }
            }
            $current = $accepted->get($revision);
            if (! $this->matchesOperation($current, $data)) {
                return false;
            }
            $cancellation = $data['status'] === 'CANCELLED'
                ? $expense->operations()->where('kind', 'cancel')->where('revision', $revision)->first() : null;
            if ($cancellation !== null && ! $this->matchesOperation($cancellation, $data)) {
                return false;
            }

            foreach ($accepted as $operation) {
                $this->accept($expense, $operation);
            }
            if ($cancellation !== null) {
                $this->accept($expense, $cancellation);
            }
            if ($data['status'] === 'CANCELLED') {
                $this->foundation->releaseOtherClaims($expense, []);
            } elseif ($revision > $expense->accepted_revision) {
                $this->foundation->releaseOtherClaims($expense, [$current->receipt_claim]);
            }

            foreach ($data['status_history'] as $item) {
                if ($item['sequence'] > ($expense->provider_sequence ?? 0)) {
                    $expense->events()->create([
                        'type' => 'finance_status', 'provider_sequence' => $item['sequence'], 'provider_status' => $item['status'],
                        'provider_occurred_at' => $item['at'], 'provider_reference' => $data['finance_reference'],
                    ]);
                }
            }
            $pending = $expense->operations()->where('state', '!=', 'accepted')->exists();
            $expense->forceFill([
                'accepted_revision' => $revision, 'provider_observation' => $data, 'provider_reference' => $data['finance_reference'],
                'provider_sequence' => $latest['sequence'], 'provider_occurred_at' => str_replace('T', ' ', substr($latest['at'], 0, 19)),
                'review_state' => $data['status'], 'cancellation_state' => $data['status'] === 'CANCELLED' ? 'CANCELLED' : null,
                'delivery_state' => $pending ? $expense->delivery_state : 'accepted',
            ])->save();

            return true;
        });
    }

    private function matchesOperation(FinanceExpenseOperation $operation, #[SensitiveParameter] array $data): bool
    {
        if ($operation->kind === 'cancel') {
            return $data['status'] === 'CANCELLED' && $data['current_revision'] === $operation->revision
                && $data['cancellation_reason'] === $operation->payload['reason'];
        }
        $revision = $data['revisions'][$operation->revision] ?? null;

        return $revision !== null && $revision['evidence_sha256'] === $operation->payload['evidence']['sha256']
            && ($data['current_revision'] !== $operation->revision || $operation->payload['total_amount'] === $data['total_amount']);
    }

    private function accept(FinanceExpense $expense, FinanceExpenseOperation $operation): void
    {
        if ($operation->state !== 'accepted') {
            $operation->update(['state' => 'accepted', 'result_code' => 'ok', 'retry_at' => null]);
            $this->event($expense, $operation, 'acceptance_confirmed', 'ok');
        }
    }

    private function event(FinanceExpense $expense, FinanceExpenseOperation $operation, string $type, ?string $code = null, ?string $wireDigest = null): void
    {
        $expense->events()->create([
            'type' => $type, 'operation_id' => $operation->id, 'actor_id' => $operation->actor_id,
            'finance_expense_evidence_version_id' => $operation->finance_expense_evidence_version_id,
            'result_code' => $code, 'wire_digest' => $wireDigest,
        ]);
    }

    public function storeContractChange(FinanceExpense $expense, array $result): void
    {
        if (($result['code'] ?? null) === 'contract_change' && in_array($result['status'] ?? null, FinanceExpenseResponse::FUTURE_STATUSES, true)) {
            $expense->events()->create(['type' => 'provider_contract_change', 'result_code' => $result['status'],
                'provider_occurred_at' => $result['at'] ?? null]);
        }
    }

    private function lockedExpense(FuelLog $fuelLog): FinanceExpense
    {
        $expense = FinanceExpense::query()->where('source_fuel_log_id', $fuelLog->id)->lockForUpdate()->first();
        if ($expense === null) {
            $this->invalid('Prepare and validate the expense first.');
        }

        return $expense;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['expense' => $message]);
    }
}

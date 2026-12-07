<?php

namespace App\Http\Controllers;

use App\Http\Requests\PrepareFinanceExpenseRequest;
use App\Models\FuelLog;
use App\Policies\FinanceExpensePolicy;
use App\Services\FinanceExpenseEligibility;
use App\Services\FinanceExpenseFoundation;
use App\Services\FinanceExpenseReceipts;
use App\Services\FinanceExpenseSynchronization;
use App\Services\FinanceExpenseWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FinanceExpenseController extends Controller
{
    public function show(Request $request, FuelLog $fuelLog, FinanceExpensePolicy $policy, FinanceExpenseFoundation $foundation, FinanceExpenseEligibility $eligibility, FinanceExpenseWorkflow $workflow, FinanceExpenseSynchronization $sync, FinanceExpenseReceipts $receipts): Response
    {
        $actor = $request->user();
        abort_unless($policy->viewStatus($actor, $fuelLog), 403);

        $expense = $foundation->find($fuelLog);
        $evidence = $expense?->currentEvidence;
        $blockers = $eligibility->blockers($fuelLog, $expense, $evidence);
        $canEdit = $expense === null || $foundation->canEdit($expense);
        $canValidate = $canEdit && $policy->validate($actor, $fuelLog)
            && $evidence !== null && (int) $evidence->prepared_by !== (int) $actor->id;
        $validation = $expense && $evidence && $blockers === [] ? $foundation->validation($expense, $evidence) : null;
        $draft = $expense === null || ($evidence !== null && $foundation->canValidateVersion($expense, $evidence));
        if ($draft && ! $validation) {
            $blockers[] = 'validation_required';
        }

        $pending = $expense?->operations()->where('state', '!=', 'accepted')->latest()->first();
        $canWrite = $workflow->canWrite();
        $observation = $expense?->provider_observation;

        return response()->view('components.fuel.finance-expense', [
            'fuelLog' => $fuelLog, 'expense' => $expense, 'evidence' => $evidence, 'details' => $evidence?->details ?? [],
            'evidenceHistory' => $expense?->evidenceVersions()->select(['id', 'version', 'scan_state', 'created_at'])->orderByDesc('version')->limit(20)->get() ?? collect(),
            'blockers' => [...$blockers, ...$eligibility->providerBlockers($evidence)],
            'messages' => FinanceExpenseEligibility::MESSAGES,
            'canPrepare' => $canEdit && $policy->prepare($actor, $fuelLog), 'canValidate' => $draft && $canValidate,
            'canSubmit' => $draft && $canWrite && $validation?->hasDistinctSubmitter($actor)
                && $policy->submit($actor, $fuelLog) && $eligibility->providerBlockers($evidence) === [],
            'canCancel' => $canWrite && $pending === null && $policy->requestChange($actor, $fuelLog)
                && in_array($observation['status'] ?? null, ['SUBMITTED', 'RETURNED'], true),
            'canRefresh' => $workflow->canRead() && $expense?->operations()->exists(),
            'canRetry' => $pending !== null && in_array($pending->state, ['dispatching', 'reconciliation_required'], true)
                && $pending->attempts < 2 && $pending->result_code !== 'idempotency_conflict'
                && $workflow->canRetry($fuelLog, $actor, $pending),
            'canSync' => $sync->allowed($actor), 'provider' => $observation, 'pending' => $pending,
            'canConfirmValidation' => $blockers === ['validation_required'], 'validation' => $validation,
            'inlineReceipts' => FinanceExpenseReceipts::inlineEnabled(), 'receiptMaxBytes' => FinanceExpenseReceipts::uploadMaxBytes(),
            'capstonePolicy' => $receipts->capstoneEnabled(),
            'receiptIntegrityVerified' => $evidence !== null && $receipts->documentAccepted($evidence)
                && ! in_array('receipt_integrity_failed', $blockers, true),
            'events' => $expense?->events()->whereNull('provider_sequence')->latest('id')->limit(20)->get() ?? collect(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(PrepareFinanceExpenseRequest $request, FuelLog $fuelLog, FinanceExpenseFoundation $foundation): JsonResponse
    {
        try {
            $details = $request->safe()->except('receipt');
            if (isset($details['capstone_policy_acknowledged'])) {
                $details['capstone_policy_acknowledged'] = true;
            }
            $foundation->prepare($fuelLog, $request->user(), $details, $request->file('receipt'));
        } catch (ValidationException $failure) {
            return $this->validationError($failure);
        }

        return response()->json(['message' => 'Evidence saved.'])->header('Cache-Control', 'private, no-store');
    }

    public function validateEvidence(Request $request, FuelLog $fuelLog, FinanceExpensePolicy $policy, FinanceExpenseFoundation $foundation): JsonResponse
    {
        abort_unless($policy->validate($request->user(), $fuelLog), 403);
        try {
            $input = Validator::make($request->all(), [
                'evidence_version_id' => ['required', 'integer', 'min:1'],
                'capstone_policy_acknowledged' => ['sometimes', 'accepted'],
            ])->validate();
            $foundation->validate($fuelLog, $request->user(), (int) $input['evidence_version_id'], isset($input['capstone_policy_acknowledged']));
        } catch (ValidationException $failure) {
            return $this->validationError($failure);
        }

        return response()->json(['message' => 'Evidence validated locally.'])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, FuelLog $fuelLog, int $version, FinanceExpensePolicy $policy, FinanceExpenseFoundation $foundation, FinanceExpenseReceipts $receipts): Response
    {
        abort_unless($policy->viewStatus($request->user(), $fuelLog), 403);
        $evidence = $foundation->find($fuelLog)?->evidenceVersions()->where('version', $version)->first();
        abort_unless($evidence, 404);
        $bytes = $receipts->verifiedBytes($evidence);
        abort_if($bytes === null, 404);

        return response($bytes)->withHeaders([
            'Content-Type' => $evidence->receipt_mime,
            'Content-Disposition' => 'attachment; filename="receipt-'.(int) $version.'.'.pathinfo($evidence->receipt_path, PATHINFO_EXTENSION).'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function operation(Request $request, FuelLog $fuelLog, string $action, FinanceExpensePolicy $policy, FinanceExpenseWorkflow $workflow, FinanceExpenseSynchronization $sync): JsonResponse
    {
        $actor = $request->user();
        abort_unless($policy->viewStatus($actor, $fuelLog), 403);
        try {
            $rules = match ($action) {
                'submit' => ['evidence_version_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:1'], 'confirm' => ['accepted']],
                'cancel' => ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:500'], 'confirm' => ['accepted']],
                'retry' => ['confirm' => ['accepted'], 'evidence_reviewed' => ['sometimes', 'accepted']],
                default => [],
            };
            $input = Validator::make($request->all(), $rules)->validate();
            match ($action) {
                'submit' => $workflow->confirm($fuelLog, $actor, (int) $input['evidence_version_id'], (int) $input['revision']),
                'cancel' => $workflow->cancel($fuelLog, $actor, (int) $input['revision'], $input['reason']),
                'refresh' => $workflow->refresh($fuelLog, $actor),
                'retry' => $workflow->retry($fuelLog, $actor, isset($input['evidence_reviewed'])),
                'sync' => null,
            };
            $result = $action === 'sync' ? $sync->run($actor) : null;
        } catch (ValidationException $failure) {
            return $this->validationError($failure);
        }

        $message = match (true) {
            $result === null => 'Finance details refreshed.',
            $result['complete'] => 'Finance status synchronization complete for accessible expenses.',
            default => 'Finance synchronization paused. Successfully processed updates were retained.',
        };

        return response()->json(['message' => $message])->header('Cache-Control', 'private, no-store');
    }

    private function validationError(ValidationException $failure): JsonResponse
    {
        return response()->json(['message' => 'Review the expense evidence.', 'errors' => $failure->errors()], 422)
            ->header('Cache-Control', 'private, no-store');
    }
}

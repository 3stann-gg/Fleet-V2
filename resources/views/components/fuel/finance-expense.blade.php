<div class="detail-section-heading detail-section-heading--standalone">
    <h3>Finance Expense</h3>
</div>

<p>Fleet cost: PHP {{ $fuelLog->cost ?? 'Unavailable' }}. Pilot payment: vendor credit only.</p>
<p>Finance review status: {{ isset($provider) ? str_replace('_', ' ', $provider['status']) : 'No provider status available' }}.</p>
<p>Finance reviews submitted expenses. Accounting approval and payment processing are outside this release.</p>
@if($expense)
    <p>Delivery: {{ match ($expense->delivery_state) {
        'dispatching' => 'Submitting',
        'reconciliation_required' => 'Confirming receipt with Finance',
        'failed' => 'Submission failed',
        'accepted' => 'Confirmed by Finance',
        default => 'Not submitted',
    } }}.</p>
@endif
@if($pending?->result_code === 'duplicate_receipt')
    <p>Finance detected a duplicate receipt. Contact Finance to reconcile it.{{ $pending->existing_reference ? ' Existing reference '.$pending->existing_reference.'.' : '' }}</p>
@elseif($pending?->result_code === 'evidence_checksum_mismatch')
    <p>Finance reported a receipt checksum mismatch. Review the retained evidence before any further action.</p>
@elseif($pending?->result_code === 'evidence_invalid')
    <p>Finance rejected the receipt format, contents, or size. Ask Finance to reconcile the revision before making a correction.</p>
@elseif($pending?->result_code === 'request_too_large')
    <p>The complete request exceeded the submission limit. Contact the pilot administrator to review the retained attempt.</p>
@elseif($pending?->result_code === 'idempotency_conflict')
    <p>Finance reported conflicting contents for this revision. Contact Finance to reconcile the original reference.</p>
@elseif($pending?->state === 'reconciliation_required')
    <p role="status">The outcome is unresolved. Keep the original expense and use Finance status reconciliation.</p>
@endif
@if($provider)
    <p>Finance reference {{ $provider['finance_reference'] }} · Accepted revision {{ $provider['current_revision'] }}.</p>
    @foreach(['review_remarks' => 'Finance remarks', 'rejection_reason' => 'Rejection reason', 'cancellation_reason' => 'Cancellation reason'] as $field => $label)
        @if($provider[$field] !== null)
            <p><strong>{{ $label }}</strong> {{ $provider[$field] }}</p>
        @endif
    @endforeach
    <details>
        <summary>Finance revision and status history</summary>
        <ul>
            @foreach(array_reverse(array_slice($provider['revisions'], -20)) as $revision)
                <li>Revision {{ $revision['revision'] }} · {{ $revision['status'] }} · {{ $revision['accepted_at'] }}</li>
            @endforeach
        </ul>
        <ul>
            @foreach(array_reverse(array_slice($provider['status_history'], -20)) as $status)
                <li>{{ str_replace('_', ' ', $status['status']) }} · Revision {{ $status['revision'] }} · {{ $status['at'] }} · {{ $status['by'] }}
                    @if($status['remarks'] !== null) <p>{{ $status['remarks'] }}</p> @endif
                </li>
            @endforeach
        </ul>
    </details>
@endif
@if($canRefresh || $canSync)
    <div class="finance-expense-actions">
        @foreach(['refresh' => [$canRefresh, 'Refresh Finance status'], 'sync' => [$canSync, 'Synchronize Finance statuses']] as $action => [$allowed, $text])
            @if($allowed)
                <form method="post" action="{{ route('fuel.finance-expense.operation', [$fuelLog, $action]) }}">
                    @csrf
                    <button type="submit" class="btn-outline">{{ $text }}</button>
                </form>
            @endif
        @endforeach
    </div>
@endif
@if($canRetry)
    <form method="post" action="{{ route('fuel.finance-expense.operation', [$fuelLog, 'retry']) }}">
        @csrf
        @if($pending->result_code === 'evidence_checksum_mismatch')
            <label><input type="checkbox" name="evidence_reviewed" value="1" required> I investigated the checksum mismatch and corrected the receipt delivery problem.</label>
        @endif
        <label><input type="checkbox" name="confirm" value="1" required> Retry the original operation only if Finance confirms it is still absent.</label>
        <button type="submit" class="btn-outline">Reconcile and retry</button>
    </form>
@endif
@if($canCancel)
    <details>
        <summary>Cancel Finance expense</summary>
        <form method="post" action="{{ route('fuel.finance-expense.operation', [$fuelLog, 'cancel']) }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $provider['current_revision'] }}">
            <label>Cancellation reason <textarea name="reason" maxlength="500" required></textarea></label>
            <label><input type="checkbox" name="confirm" value="1" required> Cancel revision {{ $provider['current_revision'] }} of {{ $provider['finance_reference'] }}.</label>
            <button type="submit" class="btn-outline">Confirm cancellation</button>
        </form>
    </details>
@endif
<dl class="view-fuel-details">
    <div><dt>Permanent transaction reference</dt><dd>{{ $expense?->fleet_transaction_id ?? 'Assigned when evidence is saved' }}</dd></div>
    <div><dt>Vehicle reference</dt><dd>{{ $fuelLog->vehicle_id ?? 'Unavailable' }}</dd></div>
    <div><dt>Plate number</dt><dd>{{ $fuelLog->vehicle?->plate_number ?? 'Unavailable' }}</dd></div>
    <div><dt>Driver</dt><dd>{{ \App\Support\FinanceExpensePayload::driverName($fuelLog) ?: 'Unavailable' }}</dd></div>
    <div><dt>Whole-kilometer odometer</dt><dd>{{ \App\Support\FinanceExpenseContract::odometer($fuelLog->odometer) ?? 'Review required' }}</dd></div>
</dl>

@if($validation)
    <p>Fleet validation completed by user {{ $validation->validated_by }} on {{ $validation->validated_at->format('Y-m-d H:i') }}.</p>
    @if($canSubmit)
        <details>
            <summary>{{ $expense->accepted_revision ? 'Submit corrected revision' : 'Submit to Finance' }}</summary>
            <form method="post" action="{{ route('fuel.finance-expense.operation', [$fuelLog, 'submit']) }}">
                @csrf
                <input type="hidden" name="evidence_version_id" value="{{ $evidence->id }}">
                <input type="hidden" name="revision" value="{{ $validation->revision }}">
                <dl class="view-fuel-details">
                    <div><dt>Transaction</dt><dd>{{ $expense->fleet_transaction_id }} · Revision {{ $validation->revision }}</dd></div>
                    <div><dt>Vendor and invoice</dt><dd>{{ $details['vendor_name'] }} · {{ ($details['receipt_series'] ?? '').$details['receipt_number'] }}</dd></div>
                    <div><dt>Total</dt><dd>PHP {{ $details['total_amount'] }}</dd></div>
                    <div><dt>VAT breakdown</dt><dd>Vatable {{ $details['vatable_sales'] }}, VAT {{ $details['vat_amount'] }}, Exempt {{ $details['vat_exempt_sales'] }}, Zero-rated {{ $details['zero_rated_sales'] }}</dd></div>
                    <div><dt>Cost center and payment</dt><dd>FLEET-01 · VENDOR_CREDIT</dd></div>
                    <div><dt>Verified receipt and validator</dt><dd>Receipt version {{ $evidence->version }} · User {{ $validation->validated_by }}</dd></div>
                </dl>
                <label><input type="checkbox" name="confirm" value="1" required> Submit this verified invoice for Finance review.</label>
                <button type="submit" class="btn-primary">Confirm submission</button>
            </form>
        </details>
    @endif
@endif

<ul class="finance-expense-blockers" aria-label="Expense eligibility">
    @foreach($blockers as $blocker)
        <li>{{ $messages[$blocker] }}</li>
    @endforeach
</ul>

@if($evidence)
    <p>Local receipt screening: {{ in_array('local_document_match', $blockers, true) ? 'Potential match found' : 'No conflict found in checked Fleet fuel references' }}.</p>
    <p>Receipt version {{ $evidence->version }} · {{ match ($evidence->scan_state) {
        'clean' => 'Antivirus scan passed',
        'unscanned' => 'File type and size verified. Antivirus scanning was not performed.',
        default => 'Quarantined',
    } }}</p>
    @if($receiptIntegrityVerified)
        <p>Stored file checksum verified. <a href="{{ route('fuel.finance-expense.download', [$fuelLog, $evidence->version]) }}">Download private receipt</a></p>
    @elseif(in_array('receipt_integrity_failed', $blockers, true))
        <p>Stored file checksum could not be verified.</p>
    @endif
@endif

@php
    $textFields = [
        'vendor_name' => 'Vendor name', 'vendor_tin' => 'Vendor TIN', 'vendor_branch_reference' => 'Verified vendor branch reference',
        'receipt_series' => 'Receipt series', 'receipt_number' => 'Receipt number',
        'purchase_reference' => 'Purchase authorization reference', 'settlement_reference' => 'Unpaid verification reference',
        'procurement_reference' => 'Procurement screening reference', 'payment_reference' => 'Vendor credit reference',
    ];
    $selectFields = [
        'receipt_type' => ['Receipt type', ['OR' => 'OR', 'SI' => 'SI']],
        'invoice_type' => ['Purchase classification', ['external' => 'External fuel invoice', 'internal_stock' => 'Internal stock', 'prepaid' => 'Prepaid fuel', 'reimbursement' => 'Employee reimbursement', 'unknown' => 'Unknown']],
        'settlement_status' => ['Settlement status', ['unpaid' => 'Verified unpaid', 'paid' => 'Paid', 'partial' => 'Partially paid', 'unknown' => 'Unknown']],
        'procurement_status' => ['Local Procurement check', ['clear' => 'No Procurement PO found', 'linked' => 'Linked to a Procurement PO', 'unknown' => 'Unknown']],
        'vat_treatment' => ['VAT treatment', ['VATABLE' => 'Vatable', 'NON_VAT' => 'Non-VAT', 'VAT_EXEMPT' => 'VAT exempt', 'ZERO_RATED' => 'Zero-rated', 'MIXED' => 'Mixed']],
        'finance_fuel_type' => ['Finance fuel type from receipt', array_combine(\App\Support\FinanceExpenseContract::FUEL_TYPES, \App\Support\FinanceExpenseContract::FUEL_TYPES)],
    ];
    $amountFields = [
        'quantity_liters' => 'Receipt liters (3 decimals)', 'unit_price' => 'VAT-inclusive unit price (4 decimals)',
        'vatable_sales' => 'Vatable sales', 'vat_amount' => 'VAT amount', 'vat_exempt_sales' => 'VAT-exempt sales',
        'zero_rated_sales' => 'Zero-rated sales', 'total_amount' => 'Gross invoice total (PHP)',
    ];
@endphp

@if($canPrepare || $evidence)
    <form method="post" action="{{ route('fuel.finance-expense.store', $fuelLog) }}" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="expected_evidence_version_id" value="{{ $evidence?->id }}">
        <fieldset class="finance-expense-fields" @disabled(!$canPrepare)>
            <legend>{{ ($provider['status'] ?? null) === 'RETURNED' ? 'Prepare corrected evidence' : 'Receipt and purchase evidence' }}</legend>
            <p>Use a nine-digit TIN and a three- or five-digit branch code, for example 000-123-456-001.</p>
            @foreach($textFields as $field => $label)
                <label>{{ $label }}
                    <input type="text" name="{{ $field }}" value="{{ $details[$field] ?? '' }}" @required(in_array($field, ['vendor_name', 'vendor_tin', 'receipt_number'], true))>
                </label>
            @endforeach
            <label>Receipt date
                <input type="date" name="receipt_date" value="{{ $details['receipt_date'] ?? '' }}" required>
            </label>
            <label>Refuel date {{ $fuelLog->date?->format('Y-m-d') }}
                <textarea name="receipt_date_explanation" maxlength="500" placeholder="Explain a difference between the receipt and refuel dates">{{ $details['receipt_date_explanation'] ?? '' }}</textarea>
            </label>
            @foreach($selectFields as $field => [$label, $options])
                <label>{{ $label }}
                    <select name="{{ $field }}" @required($field === 'receipt_type')>
                        <option value="">Select</option>
                        @foreach($options as $value => $display)
                            <option value="{{ $value }}" @selected(($details[$field] ?? null) === $value)>{{ $display }}</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
            @foreach($amountFields as $field => $label)
                <label>{{ $label }}
                    <input type="text" inputmode="decimal" name="{{ $field }}" value="{{ $details[$field] ?? '' }}">
                </label>
            @endforeach
            @if($canPrepare)
                <div class="finance-receipt-upload">
                    <label>Receipt file (JPG, PNG, or PDF, up to {{ $inlineReceipts ? '5 MiB' : number_format($receiptMaxBytes).' bytes' }})
                        <input type="file" name="receipt" accept=".jpg,.jpeg,.png,.pdf" data-receipt-max-bytes="{{ $receiptMaxBytes }}" @required(!$evidence)>
                    </label>
                    @if($inlineReceipts)
                        <p>The exact limit is 5,242,880 bytes. Aim for 1–2 MB for phone photos.</p>
                    @endif
                </div>
                @if($capstonePolicy)
                    <label class="finance-policy-acknowledgement">
                        <input type="checkbox" name="capstone_policy_acknowledged" value="1" required>
                        <span>I acknowledge the limited document policy. Fleet verifies the file type, size, and integrity. Antivirus scanning is not performed.</span>
                    </label>
                @endif
            @endif
            <label>Expense notes
                <textarea name="notes" maxlength="500">{{ $details['notes'] ?? '' }}</textarea>
            </label>
        </fieldset>
        @if($canPrepare)
            <button type="submit" class="btn-primary">Save evidence version</button>
        @endif
    </form>
@endif

@if($canValidate && $canConfirmValidation)
    <form method="post" action="{{ route('fuel.finance-expense.validate', $fuelLog) }}">
        @csrf
        <input type="hidden" name="evidence_version_id" value="{{ $evidence->id }}">
        @if($evidence->scan_state === 'unscanned')
            <label class="finance-policy-acknowledgement">
                <input type="checkbox" name="capstone_policy_acknowledged" value="1" required>
                <span>I acknowledge that antivirus scanning was not performed on this receipt.</span>
            </label>
        @endif
        <button type="submit" class="btn-outline">Confirm local validation</button>
    </form>
@endif

@if($events->isNotEmpty())
    <details>
        <summary>Preparation and validation history</summary>
        <ul>
            @foreach($events as $event)
                <li>{{ match ($event->type) {
                        'locally_validated' => 'Validated locally',
                        'prepared' => 'Evidence prepared',
                        'intent_confirmed' => 'Finance action confirmed',
                        'dispatch_claimed', 'dispatch_started' => 'Finance submission attempt',
                        'reconciliation_required' => 'Reconciliation required',
                        'lookup_started', 'lookup_completed' => 'Finance status lookup',
                        'acceptance_confirmed' => 'Finance acceptance confirmed',
                        'provider_contract_change' => 'Finance returned a status outside the review-only contract',
                        default => 'Finance action failed',
                    } }}
                    @if($event->actor_id) by user {{ $event->actor_id }} @endif
                    on {{ $event->created_at->format('Y-m-d H:i') }}</li>
            @endforeach
        </ul>
    </details>
@endif

@if($evidenceHistory->isNotEmpty())
    <details>
        <summary>Receipt evidence versions</summary>
        <ul>
            @foreach($evidenceHistory as $entry)
                <li>Version {{ $entry->version }} · {{ match ($entry->scan_state) {
                    'clean' => 'Antivirus scan passed',
                    'unscanned' => 'Antivirus scanning was not performed',
                    default => 'Quarantined',
                } }}
                    · {{ $entry->created_at->format('Y-m-d H:i') }}</li>
            @endforeach
        </ul>
    </details>
@endif

<p role="status" data-expense-feedback></p>

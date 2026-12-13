<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReviewTrafficViolationRequest;
use App\Http\Requests\SettleTrafficViolationRequest;
use App\Http\Requests\StoreTrafficViolationRequest;
use App\Http\Requests\UpdateTrafficViolationRequest;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\TrafficViolation;
use App\Models\Vehicle;
use App\Services\AuditLogService;
use App\Services\NcapNoticeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TrafficViolationController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private NcapNoticeService $ncap) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', TrafficViolation::class);

        $query = $this->visibleQuery($request);
        $this->applyFilters($query, $request);

        $trafficViolations = $query->latest('violation_date')->latest('id')->paginate(15)->withQueryString();
        $overviewQuery = $this->visibleQuery($request)->whereNull('archived_at');
        $overview = [
            'total' => (clone $overviewQuery)->count(),
            'under_review' => (clone $overviewQuery)->whereIn('status', ['reported', 'under_review', 'contested'])->count(),
            'for_settlement' => (clone $overviewQuery)->where('status', 'for_settlement')->count(),
            'unpaid' => (clone $overviewQuery)->whereIn('payment_status', ['unpaid', 'partially_paid'])->count(),
            'closed_settled' => (clone $overviewQuery)->whereIn('status', ['closed', 'settled'])->count(),
            'ncap_contest_due' => (clone $overviewQuery)
                ->where('apprehension_method', TrafficViolation::METHOD_NCAP)
                ->whereNull('contest_filed_date')
                ->whereIn('status', NcapNoticeService::OPEN_FOR_CONTEST_STATUSES)
                ->whereNotNull('contest_deadline')
                ->whereDate('contest_deadline', '>=', today()->toDateString())
                ->whereDate('contest_deadline', '<=', today()->addDays((int) config('fleet_ncap.reminder_days'))->toDateString())
                ->count(),
        ];

        $canMutateOperationalDetails = $request->user()->hasPermission('traffic_violations.create')
            || $request->user()->hasPermission('traffic_violations.update');
        $drivers = $canMutateOperationalDetails
            ? Driver::query()->select(['id', 'first_name', 'last_name', 'license_expiry', 'clutch_authorization'])
                ->with(['licenseCodes:id,driver_id,code', 'qualifications:id,driver_id,vehicle_type'])
                ->whereNull('archived_at')->orderBy('last_name')->orderBy('first_name')->get()
            : collect();
        $vehicles = $canMutateOperationalDetails
            ? Vehicle::query()->select(['id', 'plate_number', 'vehicle_type', 'lto_vehicle_category', 'registration_expiry', 'transmission_type'])
                ->whereNull('archived_at')->orderBy('plate_number')->get()
            : collect();
        $dispatches = $canMutateOperationalDetails
            ? Dispatch::query()->select(['id', 'dispatch_number', 'reservation_id', 'dispatch_date'])
                ->with(['reservation:id,vehicle_id,driver_id', 'tripLog:id,dispatch_id'])
                ->whereNull('archived_at')->latest('dispatch_date')->limit(250)->get()
            : collect();

        return view('traffic-violations.index', [
            'trafficViolations' => $trafficViolations,
            'overview' => $overview,
            'drivers' => $drivers,
            'vehicles' => $vehicles,
            'dispatches' => $dispatches,
            'typeLabels' => TrafficViolation::TYPE_LABELS,
            'responsibilityLabels' => TrafficViolation::RESPONSIBILITY_LABELS,
            'statusLabels' => TrafficViolation::STATUS_LABELS,
            'paymentStatusLabels' => TrafficViolation::PAYMENT_STATUS_LABELS,
            'apprehensionMethodLabels' => TrafficViolation::APPREHENSION_METHOD_LABELS,
            'ncapDeadlines' => $trafficViolations->getCollection()
                ->filter(fn (TrafficViolation $violation): bool => $violation->isNcap())
                ->mapWithKeys(fn (TrafficViolation $violation): array => [$violation->id => $this->ncap->deadlineState($violation)]),
            'ncapReminderDays' => (int) config('fleet_ncap.reminder_days'),
            'ncapDefaultContestDays' => (int) config('fleet_ncap.default_contest_days'),
        ]);
    }

    public function show(Request $request, TrafficViolation $trafficViolation): JsonResponse
    {
        $this->authorize('view', $trafficViolation);

        $trafficViolation->load($this->relations());

        if (! $request->user()->hasPermission('traffic_violations.settlement')
            && ! $request->user()->hasPermission('traffic_violations.financial.view')) {
            $trafficViolation->makeHidden([
                'fine_amount', 'due_date', 'payment_status', 'payment_status_label',
                'payment_date', 'payment_reference', 'settlement_notes',
            ]);
        }

        $payload = ['traffic_violation' => $trafficViolation, 'ncap' => $this->ncap->present($trafficViolation)];
        if ($trafficViolation->archived_at === null && $request->user()->can('review', $trafficViolation)) {
            $payload['review_statuses'] = array_values(array_filter(
                array_keys(TrafficViolation::STATUS_LABELS),
                fn (string $status): bool => $trafficViolation->canTransitionTo($status),
            ));
        }

        return response()->json($payload);
    }

    public function store(StoreTrafficViolationRequest $request): JsonResponse
    {
        $validated = $this->ncap->prepare($request->validated());

        $trafficViolation = DB::transaction(function () use ($request, $validated): TrafficViolation {
            $trafficViolation = TrafficViolation::create([
                ...$validated,
                'responsibility' => 'under_review',
                'status' => 'reported',
                'payment_status' => 'not_applicable',
                'reported_by' => $request->user()->id,
            ]);

            AuditLogService::log(
                module: 'Traffic Violation Management',
                action: 'Violation Created',
                description: $trafficViolation->isNcap()
                    ? "NCAP notice {$trafficViolation->notice_number} was recorded as traffic violation #{$trafficViolation->id}."
                    : "Traffic violation #{$trafficViolation->id} was recorded.",
                record: $trafficViolation,
                newValues: [...$this->auditValues($trafficViolation), ...($this->ncap->auditSummary($trafficViolation) ?? [])]
            );

            return $trafficViolation;
        });

        return response()->json([
            'message' => 'Traffic violation recorded successfully.',
            'traffic_violation' => $trafficViolation->load($this->relations()),
        ], 201);
    }

    public function update(UpdateTrafficViolationRequest $request, TrafficViolation $trafficViolation): JsonResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($trafficViolation, $validated): void {
            $trafficViolation = TrafficViolation::query()
                ->lockForUpdate()
                ->findOrFail($trafficViolation->id);

            abort_if($trafficViolation->archived_at !== null, 422, 'Archived traffic violations cannot be edited.');
            $validated = $this->ncap->prepare($validated, $trafficViolation);

            if ($trafficViolation->contest_filed_date !== null && $validated['apprehension_method'] !== TrafficViolation::METHOD_NCAP) {
                throw ValidationException::withMessages([
                    'apprehension_method' => 'A contest was already filed for this NCAP notice, so it cannot be changed to an on-site citation.',
                ]);
            }

            $oldValues = $this->auditValues($trafficViolation);
            $trafficViolation->update($validated);

            AuditLogService::log(
                module: 'Traffic Violation Management',
                action: 'Violation Edited',
                description: "Traffic violation #{$trafficViolation->id} was edited.",
                record: $trafficViolation,
                oldValues: $oldValues,
                newValues: [...$this->auditValues($trafficViolation), ...($this->ncap->auditSummary($trafficViolation) ?? [])]
            );

            if ($oldValues['fine_amount'] !== $trafficViolation->fine_amount) {
                $this->logFieldChange($trafficViolation, 'Fine Amount Changed', $oldValues, 'fine_amount');
            }
        });

        return response()->json([
            'message' => 'Traffic violation updated successfully.',
            'traffic_violation' => $trafficViolation->fresh()->load($this->relations()),
        ]);
    }

    public function review(ReviewTrafficViolationRequest $request, TrafficViolation $trafficViolation): JsonResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($request, $trafficViolation, $validated): void {
            $trafficViolation = TrafficViolation::query()
                ->lockForUpdate()
                ->findOrFail($trafficViolation->id);

            abort_if($trafficViolation->archived_at !== null, 422, 'Archived traffic violations cannot be reviewed.');

            if (! $trafficViolation->canTransitionTo($validated['status'])) {
                throw ValidationException::withMessages([
                    'status' => 'That status transition is not allowed from the current status.',
                ]);
            }

            $validated = $this->validatedContest($trafficViolation, $validated);
            $oldValues = $this->auditValues($trafficViolation);
            $trafficViolation->fill($validated);
            $trafficViolation->reviewed_by = $request->user()->id;
            $trafficViolation->reviewed_at = now();
            $trafficViolation->resolved_at = in_array($validated['status'], TrafficViolation::RESOLVED_STATUSES, true)
                ? ($trafficViolation->resolved_at ?? now())
                : null;
            $trafficViolation->save();

            AuditLogService::log(
                module: 'Traffic Violation Management', action: 'Violation Reviewed',
                description: "Traffic violation #{$trafficViolation->id} was reviewed.", record: $trafficViolation,
                oldValues: $oldValues, newValues: $this->auditValues($trafficViolation)
            );

            foreach ([
                'responsibility' => 'Responsibility Changed',
                'status' => 'Status Changed',
            ] as $field => $action) {
                if ($oldValues[$field] !== $trafficViolation->{$field}) {
                    $this->logFieldChange($trafficViolation, $action, $oldValues, $field);
                }
            }
        });

        return response()->json(['message' => 'Traffic violation review saved successfully.']);
    }

    public function settlement(SettleTrafficViolationRequest $request, TrafficViolation $trafficViolation): JsonResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($trafficViolation, $validated): void {
            $trafficViolation = TrafficViolation::query()
                ->lockForUpdate()
                ->findOrFail($trafficViolation->id);

            abort_if($trafficViolation->archived_at !== null, 422, 'Archived traffic violations cannot be settled.');
            $oldValues = $this->auditValues($trafficViolation);
            $trafficViolation->update($validated);
            AuditLogService::log(
                module: 'Traffic Violation Management', action: 'Settlement Recorded',
                description: "Settlement information for traffic violation #{$trafficViolation->id} was updated.",
                record: $trafficViolation, oldValues: $oldValues, newValues: $this->auditValues($trafficViolation)
            );
            if ($oldValues['payment_status'] !== $trafficViolation->payment_status) {
                $this->logFieldChange($trafficViolation, 'Payment Status Changed', $oldValues, 'payment_status');
            }
            if ($oldValues['fine_amount'] !== $trafficViolation->fine_amount) {
                $this->logFieldChange($trafficViolation, 'Fine Amount Changed', $oldValues, 'fine_amount');
            }
        });

        return response()->json(['message' => 'Settlement information updated successfully.']);
    }

    public function archive(Request $request, TrafficViolation $trafficViolation): JsonResponse
    {
        $this->authorize('archive', $trafficViolation);
        $reason = $this->validateArchiveReason($request);

        DB::transaction(function () use ($request, $trafficViolation, $reason): void {
            $trafficViolation = TrafficViolation::query()
                ->lockForUpdate()
                ->findOrFail($trafficViolation->id);

            abort_if($trafficViolation->archived_at !== null, 422, 'Traffic violation is already archived.');
            abort_unless($trafficViolation->canBeArchived(), 422, 'Only resolved traffic violations without an outstanding fine may be archived.');
            $oldValues = $this->auditValues($trafficViolation);
            $trafficViolation->update(['archived_at' => now(), 'archived_by' => $request->user()->id]);
            AuditLogService::log(
                module: 'Traffic Violation Management', action: 'Violation Archived',
                description: "Traffic violation #{$trafficViolation->id} was archived.", record: $trafficViolation,
                oldValues: $oldValues, newValues: [...$this->auditValues($trafficViolation), 'reason' => $reason]
            );
        });

        return response()->json(['message' => 'Traffic violation archived successfully.']);
    }

    public function restore(Request $request, TrafficViolation $trafficViolation): JsonResponse
    {
        $this->authorize('restore', $trafficViolation);
        $reason = $this->validateArchiveReason($request);

        DB::transaction(function () use ($trafficViolation, $reason): void {
            $trafficViolation = TrafficViolation::query()
                ->lockForUpdate()
                ->findOrFail($trafficViolation->id);

            abort_if($trafficViolation->archived_at === null, 422, 'Traffic violation is not archived.');
            $oldValues = $this->auditValues($trafficViolation);
            $trafficViolation->update(['archived_at' => null, 'archived_by' => null]);
            AuditLogService::log(
                module: 'Traffic Violation Management', action: 'Violation Restored',
                description: "Traffic violation #{$trafficViolation->id} was restored.", record: $trafficViolation,
                oldValues: $oldValues, newValues: [...$this->auditValues($trafficViolation), 'reason' => $reason]
            );
        });

        return response()->json(['message' => 'Traffic violation restored successfully.']);
    }

    /**
     * Trips that had the vehicle on the road at the capture time, for identifying the driver
     * named in an NCAP notice. Available to users who record or edit violations.
     */
    public function driverMatch(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()->hasPermission('traffic_violations.create') || $request->user()->hasPermission('traffic_violations.update'),
            403
        );

        $validated = $request->validate([
            'vehicle_id' => ['required', 'integer', 'exists:vehicles,id'],
            'violation_date' => ['required', 'date'],
            'violation_time' => ['nullable', 'date_format:H:i'],
        ]);

        return response()->json($this->ncap->driverMatches(
            (int) $validated['vehicle_id'],
            $validated['violation_date'],
            $validated['violation_time'] ?? null,
        ));
    }

    /**
     * An NCAP notice can be marked Contested only with the date the contest was filed, on or
     * before the contest deadline. On-site citations never keep a contest filing date.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function validatedContest(TrafficViolation $trafficViolation, array $validated): array
    {
        if (! $trafficViolation->isNcap()) {
            unset($validated['contest_filed_date']);

            return $validated;
        }

        $filed = $validated['contest_filed_date'] ?? null;

        if ($validated['status'] === 'contested' && $trafficViolation->status !== 'contested') {
            if (blank($filed)) {
                throw ValidationException::withMessages(['contest_filed_date' => 'Enter the date the contest was filed with the issuing agency.']);
            }

            $filedDate = CarbonImmutable::parse($filed)->startOfDay();

            if ($trafficViolation->notice_received_date !== null && $filedDate->lt($trafficViolation->notice_received_date->copy()->startOfDay())) {
                throw ValidationException::withMessages(['contest_filed_date' => 'The contest cannot be filed before the notice was received ('.$trafficViolation->notice_received_date->toDateString().').']);
            }

            if ($trafficViolation->contest_deadline !== null && $filedDate->gt($trafficViolation->contest_deadline->copy()->startOfDay())) {
                throw ValidationException::withMessages(['contest_filed_date' => 'The contest period on this notice ended on '.$trafficViolation->contest_deadline->toDateString().'. Record the outcome instead (for settlement, dismissed or closed).']);
            }

            $validated['contest_filed_date'] = $filedDate->toDateString();

            return $validated;
        }

        unset($validated['contest_filed_date']);

        return $validated;
    }

    private function validateArchiveReason(Request $request): string
    {
        abort_if(array_diff(array_keys($request->all()), ['reason', '_method', '_token']) !== [], 403);

        return $request->validate(['reason' => ['required', 'string', 'max:5000']])['reason'];
    }

    private function visibleQuery(Request $request): Builder
    {
        $query = TrafficViolation::query()->with($this->relations());

        if ($request->user()->hasRole('driver')) {
            $driverId = $request->user()->driverProfile?->id;
            $driverId ? $query->where('driver_id', $driverId) : $query->whereRaw('1 = 0');
        }

        if ($request->user()->hasRole('maintenance')) {
            $query->whereIn('violation_type', ['registration_document_issue', 'vehicle_equipment_issue']);
        }

        return $query;
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $request->boolean('show_archived')
            ? $query->whereNotNull('archived_at')
            : $query->whereNull('archived_at');

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('citation_number', 'like', "%{$search}%")
                    ->orWhere('notice_number', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('issuing_agency', 'like', "%{$search}%")
                    ->orWhereHas('driver', fn (Builder $driver) => $driver
                        ->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%"))
                    ->orWhereHas('vehicle', fn (Builder $vehicle) => $vehicle->where('plate_number', 'like', "%{$search}%"));
            });
        }

        foreach (['vehicle_id', 'driver_id'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->integer($field));
            }
        }
        foreach (['violation_type', 'responsibility', 'status', 'payment_status', 'issuing_agency', 'apprehension_method'] as $field) {
            if ($request->filled($field) && $request->input($field) !== 'all') {
                $query->where($field, $request->input($field));
            }
        }
        if ($request->filled('date_from')) {
            $query->whereDate('violation_date', '>=', $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('violation_date', '<=', $request->input('date_to'));
        }
    }

    private function relations(): array
    {
        return [
            'driver:id,first_name,last_name,license_expiry,clutch_authorization',
            'driver.licenseCodes:id,driver_id,code',
            'driver.qualifications:id,driver_id,vehicle_type',
            'vehicle:id,plate_number,vehicle_type,lto_vehicle_category,registration_expiry,transmission_type',
            'dispatch:id,dispatch_number,reservation_id,dispatch_date,trip_status',
            'dispatch.reservation:id,reservation_number,vehicle_id,driver_id,schedule_date,status',
            'tripLog:id,dispatch_id', 'reservation:id,reservation_number,vehicle_id,driver_id,schedule_date,status',
            'reporter:id,name', 'reviewer:id,name',
        ];
    }

    private function auditValues(TrafficViolation $trafficViolation): array
    {
        return $trafficViolation->only([
            'citation_number', 'violation_date', 'violation_time', 'location', 'issuing_agency', 'violation_type',
            'apprehension_method', ...TrafficViolation::NCAP_FIELDS,
            'description', 'notes', 'driver_id', 'vehicle_id', 'dispatch_id', 'trip_log_id', 'reservation_id',
            'responsibility', 'responsibility_notes', 'status', 'fine_amount', 'due_date', 'payment_status',
            'payment_date', 'payment_reference', 'settlement_notes', 'reported_by', 'reviewed_by', 'reviewed_at',
            'resolved_at', 'archived_at', 'archived_by',
        ]);
    }

    private function logFieldChange(
        TrafficViolation $trafficViolation,
        string $action,
        array $oldValues,
        string $field
    ): void {
        AuditLogService::log(
            module: 'Traffic Violation Management', action: $action,
            description: "{$action} for traffic violation #{$trafficViolation->id}.", record: $trafficViolation,
            oldValues: [$field => $oldValues[$field]], newValues: [$field => $trafficViolation->{$field}]
        );
    }
}

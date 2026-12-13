<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\FleetSetting;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\AuditLogService;
use App\Services\VehicleOdometerCorrectionService;
use App\Services\VehicleOdometerService;
use App\Services\VehicleOperationalHealthService;
use App\Services\VehicleRegistrationService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VehicleController extends Controller
{
    use AuthorizesRequests;

    /**
     * Display a listing of the resource.
     */
    private function getVehicleSettings(): array
    {
        $record = FleetSetting::query()
            ->latest('id')
            ->first();

        $settings = $record?->settings ?? [];

        $vehicleSettings = $settings['vehicles'] ?? [];

        $allowedStatuses = Vehicle::MANUAL_STATUSES;

        $defaultStatus =
            $vehicleSettings['defaultStatus'] ?? 'Available';

        if (! in_array($defaultStatus, $allowedStatuses, true)) {
            $defaultStatus = 'Available';
        }

        return [
            'requirePlateNumber' => $vehicleSettings['requirePlateNumber'] ?? true,

            'requireDepartment' => $vehicleSettings['requireDepartment'] ?? false,

            'defaultStatus' => $defaultStatus,
        ];
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', Vehicle::class);

        $user = $request->user();
        $showDriverDetails = $user->hasPermission('drivers.view');

        $query = Vehicle::with([
            'drivers',
            'lastCompletedMaintenance',
            'capabilities',
        ]);

        if ($request->boolean('show_archived')) {
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
        }

        $query =
        $this->applyVehicleVisibility(
            $query,
            $user
        );

        if ($request->filled('search')) {

            $search = $request->search;

            $query->where(function ($q) use ($search, $showDriverDetails) {
                $q->where('brand', 'like', "%{$search}%")
                    ->orWhere('model', 'like', "%{$search}%")
                    ->orWhere('plate_number', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%");

                if ($showDriverDetails) {
                    $q->orWhereHas('drivers', function ($driver) use ($search) {
                        $driver->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%");
                    });
                }
            });
        }

        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('vehicle_type', $request->type);
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        $sort = $request->get('sort', 'id');
        $direction = $request->get('direction', 'asc');

        $query->orderBy($sort, $direction);

        $vehicles = $query->get()->map(function ($vehicle) use ($showDriverDetails) {
            $driver = $showDriverDetails
                ? $vehicle->drivers->first()
                : null;

            return [
                'id' => $vehicle->id,
                'plate_number' => $vehicle->plate_number,
                'vehicle_type' => $vehicle->vehicle_type,
                'vehicle_condition' => $vehicle->vehicle_condition,
                'vehicle_condition_label' => $vehicle->vehicle_condition_label,
                'acquisition_date' => $vehicle->acquisition_date?->format('Y-m-d'),
                'lto_vehicle_category' => $vehicle->lto_vehicle_category,
                'required_dl_code' => $vehicle->required_dl_code,
                'department' => $vehicle->department,
                'brand' => $vehicle->brand,
                'model' => $vehicle->model,
                'purchase_date' => $vehicle->purchase_date,
                'insurance_expiry' => $vehicle->insurance_expiry,
                'capacity' => $vehicle->capacity,
                'fuel_type' => $vehicle->fuel_type,
                'powertrain_type' => $vehicle->powertrain_type,
                'powertrain_label' => $vehicle->powertrain_label,
                'tank_capacity' => $vehicle->tank_capacity,
                'current_fuel' => $vehicle->current_fuel,
                'current_odometer' => $vehicle->current_odometer,
                'odometer_state' => app(VehicleOdometerService::class)->state($vehicle),
                'battery_capacity_kwh' => $vehicle->battery_capacity_kwh,
                'battery_level_percent' => $vehicle->battery_level_percent,
                'estimated_range_km' => $vehicle->estimated_range_km,
                'charging_port_type' => $vehicle->charging_port_type,
                'transmission_type' => $vehicle->transmission_type,
                'status' => $vehicle->status,
                'readiness_status' => $vehicle->readiness_status,
                'readiness_label' => $vehicle->readiness_label,
                'fuel_level_percent' => $vehicle->fuel_level_percent,
                'capabilities' => $vehicle->capabilities->map(fn ($cap) => [
                    'id' => $cap->id,
                    'name' => $cap->name,
                    'slug' => $cap->slug,
                ]),

                'driver_name' => $driver
                    ? $driver->first_name.' '.$driver->last_name
                    : null,

                'driver_license' => $driver?->license_number,

                'notes' => $vehicle->notes,
                'archived_at' => $vehicle->archived_at,
                /*
                |--------------------------------------------------------------------------
                | Include assigned drivers for Fuel Management
                |--------------------------------------------------------------------------
                */
                // Lets fuel-recording roles without drivers.view pick a vehicle; carries no driver details.
                'has_assigned_driver' => $vehicle->drivers->isNotEmpty(),
                'drivers' => $showDriverDetails
                    ? $vehicle->drivers->map(function ($driver) {
                        return [
                            'id' => $driver->id,
                            'first_name' => $driver->first_name,
                            'last_name' => $driver->last_name,
                            'license_number' => $driver->license_number,
                            'status' => $driver->status,
                        ];
                    })->values()
                    : [],
                // Last Service from Last Maintenance Complete
                'last_service' => $vehicle->lastCompletedMaintenance?->completion_date
                    ?->format('Y-m-d'),
                'last_service_record' => $vehicle->lastCompletedMaintenance
                        ? [
                            'id' => $vehicle->lastCompletedMaintenance->id,
                            'maintenance_number' => $vehicle->lastCompletedMaintenance->maintenance_number,
                            'maintenance_type' => $vehicle->lastCompletedMaintenance->maintenance_type,
                            'completion_date' => optional(
                                $vehicle->lastCompletedMaintenance->completion_date
                            )->format('Y-m-d'),
                            'cost' => $vehicle->lastCompletedMaintenance->cost,
                        ]
                        : null,

            ];
        });

        // if AJAX request
        if ($request->expectsJson()) {

            return response()->json([
                'vehicles' => $vehicles,
            ]);

        }

        $vehiclePermissions = [
            'role' => $request->user()->role,
            'canCreate' => $request->user()->can(
                'create',
                Vehicle::class
            ),
            'canUpdate' => $request->user()->hasPermission('vehicles.update'),
            'canArchive' => $request->user()->hasPermission('vehicles.archive'),
            'canBulkArchive' => $request->user()->hasPermission('vehicles.archive'),
            'canRestore' => $request->user()->hasPermission('vehicles.archive'),

            'canOpenMaintenance' => $request->user()->canViewModule('maintenance'),
        ];

        return view(
            'fleet.index',
            compact('vehiclePermissions')
        );
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->authorize('create', Vehicle::class);

        $vehicleSettings = $this->getVehicleSettings();
        $requirePlateNumber =
            (bool) $vehicleSettings['requirePlateNumber'];
        $requireDepartment =
            (bool) $vehicleSettings['requireDepartment'];
        if (! $request->filled('status')) {
            $request->merge([
                'status' => $vehicleSettings['defaultStatus'],
            ]);
        }

        $powertrainType = $request->string('powertrain_type')->toString();
        $isMotorcycle = $request->string('vehicle_type')->toString() === 'Motorcycle';
        $usesLiquidFuel = in_array(
            $powertrainType,
            ['gasoline', 'diesel', 'hybrid', 'plug_in_hybrid'],
            true
        );
        $supportsBatteryHealth = in_array($powertrainType, ['electric', 'plug_in_hybrid'], true);
        $allowedFuelTypes = match ($powertrainType) {
            'diesel' => ['Diesel'],
            'gasoline' => ['Gasoline', 'Premium Gasoline'],
            'electric' => ['Electric'],
            default => ['Diesel', 'Gasoline', 'Premium Gasoline'],
        };

        if ($powertrainType === 'electric') {
            $request->merge([
                'fuel_type' => 'Electric',
                'tank_capacity' => null,
                'current_fuel' => 0,
            ]);
        }

        $registrationService = app(VehicleRegistrationService::class);
        $request->merge(Arr::only(
            $registrationService->normalize($request->all()),
            Vehicle::REGISTRATION_IDENTIFIER_FIELDS,
        ));

        $validator = Validator::make(
            $request->all(),
            [
                'plate_number' => [
                    $requirePlateNumber
                        ? 'required'
                        : 'nullable',
                    'string',
                    'max:255',
                    Rule::unique(
                        'vehicles',
                        'plate_number'
                    ),
                ],
                'vehicle_type' => [
                    'required',
                    Rule::in(Vehicle::TYPE_OPTIONS),
                ],
                'vehicle_condition' => [
                    'required',
                    Rule::in(array_keys(Vehicle::CONDITION_LABELS)),
                ],
                'lto_vehicle_category' => [
                    'nullable',
                    Rule::in(Vehicle::LTO_VEHICLE_CATEGORIES),
                ],
                'department' => [
                    $requireDepartment
                        ? 'required'
                        : 'nullable',

                    Rule::in([
                        'Emergency',
                        'Outpatient',
                        'Laboratory',
                        'Facilities',
                        'Admin',
                        'Logistics',
                    ]),
                ],
                'brand' => 'required',
                'model' => 'required',
                'purchase_date' => 'nullable|date',
                'acquisition_date' => 'required|date',
                'insurance_expiry' => 'nullable|date',
                'capacity' => 'required|integer',
                'powertrain_type' => [
                    'required',
                    Rule::in(
                        $isMotorcycle
                            ? Vehicle::MOTORCYCLE_POWERTRAIN_TYPES
                            : array_keys(Vehicle::POWERTRAIN_LABELS)
                    ),
                ],
                'fuel_type' => [
                    Rule::requiredIf($usesLiquidFuel),
                    'nullable',
                    Rule::in($allowedFuelTypes),
                ],
                'tank_capacity' => [
                    Rule::requiredIf($usesLiquidFuel),
                    'nullable',
                    'numeric',
                    'min:0.01',
                ],
                'current_fuel' => [
                    Rule::requiredIf($usesLiquidFuel),
                    'nullable',
                    'numeric',
                    'min:0',
                    ...($usesLiquidFuel ? ['lte:tank_capacity'] : []),
                ],
                'current_odometer' => [
                    Rule::requiredIf(! $request->boolean('odometer_unknown')),
                    Rule::prohibitedIf($request->boolean('odometer_unknown') && filled($request->input('current_odometer'))),
                    'nullable',
                    'numeric',
                    'min:0',
                    'max:'.VehicleOdometerService::MAX_READING_KM,
                    'decimal:0,2',
                ],
                'odometer_unknown' => [
                    'nullable',
                    'boolean',
                ],
                'battery_capacity_kwh' => [
                    'nullable',
                    'numeric',
                    'min:0',
                ],
                'battery_level_percent' => [
                    'nullable',
                    'numeric',
                    'between:0,100',
                ],
                'estimated_range_km' => [
                    'nullable',
                    'numeric',
                    'min:0',
                ],
                'charging_port_type' => [
                    'nullable',
                    'string',
                    'max:100',
                ],
                'battery_health_percent' => [
                    Rule::prohibitedIf(! $supportsBatteryHealth),
                    'nullable',
                    'numeric',
                    'between:0,100',
                ],
                'battery_last_inspection_date' => [
                    Rule::prohibitedIf(! $supportsBatteryHealth),
                    'nullable',
                    'date',
                ],
                'engine_displacement_cc' => [
                    Rule::prohibitedIf(! $isMotorcycle || $powertrainType === 'electric'),
                    'nullable',
                    'integer',
                    'min:0',
                ],
                'transmission_type' => [
                    'nullable',
                    Rule::in(Vehicle::TRANSMISSION_TYPES),
                ],
                'helmet_available' => [
                    Rule::prohibitedIf(! $isMotorcycle),
                    'nullable',
                    'boolean',
                ],
                'cargo_box_available' => [
                    Rule::prohibitedIf(! $isMotorcycle),
                    'nullable',
                    'boolean',
                ],
                'cargo_capacity_kg' => [
                    Rule::prohibitedIf(! $isMotorcycle),
                    'nullable',
                    'numeric',
                    'min:0',
                ],
                'status' => [
                    'required',
                    Rule::in(Vehicle::MANUAL_STATUSES),
                ],
                'readiness_status' => [
                    'sometimes',
                    'nullable',
                    Rule::in(Vehicle::MANUAL_READINESS_STATUSES),
                ],
                'assigned_driver_id' => 'nullable|exists:drivers,id',
                'capabilities' => ['nullable', 'array'],
                'capabilities.*' => [
                    'integer',
                    Rule::exists((new VehicleCapability)->getTable(), 'id'),
                ],
                'notes' => 'nullable|string',
            ]
        );

        $validator->addRules($registrationService->rules($request->all(), null, $powertrainType, false));
        $validator->setCustomMessages($registrationService->messages());

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check the vehicle information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $registrationReason = $validated['registration_change_reason'] ?? null;
        unset($validated['registration_change_reason']);
        $validated = $registrationService->applyReview([], $validated, $request->user());

        if (array_key_exists('battery_health_percent', $validated)) {
            $validated['battery_health_updated_at'] = $validated['battery_health_percent'] === null
                ? null
                : now();
        }

        $driverId = $validated['assigned_driver_id'] ?? null;
        $capabilityIds = $validated['capabilities'] ?? [];

        unset($validated['assigned_driver_id'], $validated['capabilities']);

        $odometerUnknown = (bool) ($validated['odometer_unknown'] ?? false);
        unset($validated['odometer_unknown']);

        if ($odometerUnknown) {
            $validated['current_odometer'] = 0;
        }

        $vehicle = Vehicle::create($validated);

        if ($odometerUnknown) {
            app(VehicleOdometerService::class)->markUnknown($vehicle);
        } else {
            app(VehicleOdometerService::class)->record($vehicle, $vehicle->current_odometer, now(), 'vehicle_record', 'current_odometer');
        }

        $registrationService->audit(
            $vehicle,
            [],
            $registrationService->snapshot($vehicle->refresh()),
            $registrationReason,
            created: true,
        );

        $vehicle->capabilities()->sync($capabilityIds);

        if ($driverId) {
            Driver::where('id', $driverId)
                ->update([
                    'assigned_vehicle_id' => $vehicle->id,
                ]);
        }

        $vehicle->load(['drivers', 'capabilities']);

        AuditLogService::log(
            module: 'Vehicle Management',
            action: 'Created',
            description: "Created vehicle {$vehicle->plate_number}.",
            record: $vehicle,
            newValues: $this->getVehicleAuditValues(
                $vehicle
            )
        );

        return response()->json([
            'success' => true,
            'message' => 'Vehicle requested successfully.',
            'vehicle' => $vehicle,
        ]);
    }

    /**
     * Display the specified resource.
     */
    public function show(
        Request $request,
        Vehicle $vehicle,
        VehicleOperationalHealthService $healthService
    ) {
        $this->authorize(
            'view',
            $vehicle
        );

        $user =
            $request->user();

        /*
        |--------------------------------------------------------------------------
        | Driver - Assigned Vehicle Only
        |--------------------------------------------------------------------------
        */
        if ($user->hasRole('driver')) {
            $driver =
                $user->driverProfile;

            abort_unless(
                $driver &&
                (int) $driver->assigned_vehicle_id ===
                (int) $vehicle->id,
                403
            );
        }

        $relations = [
            'lastCompletedMaintenance',
            'capabilities',
            'sanitationLogs' => fn ($query) => $query->latest('id')->limit(10),
            'latestPreTripChecklist',
            'latestPostTripChecklist',
            'activeSanitationLog',
        ];

        if ($user->hasPermission('drivers.view') && ! $user->hasRole('driver')) {
            $relations[] = 'drivers';
        }

        if ($user->hasPermission('traffic_violations.view')) {
            $relations['trafficViolations'] = function ($query) use ($user): void {
                $query->select(['id', 'driver_id', 'vehicle_id', 'violation_date', 'violation_type', 'responsibility', 'status'])
                    ->whereNull('archived_at')
                    ->when($user->hasRole('driver'), fn ($builder) => $builder->where('driver_id', $user->driverProfile?->id))
                    ->when($user->hasRole('maintenance'), fn ($builder) => $builder->whereIn('violation_type', [
                        'registration_document_issue', 'vehicle_equipment_issue',
                    ]))
                    ->with('driver:id,first_name,last_name')
                    ->latest('violation_date')
                    ->limit(20);
            };
        }

        $vehicle->load($relations);

        $availableDrivers = $user->hasRole('fleet_manager', 'it_admin')
            ? Driver::whereNull('assigned_vehicle_id')
                ->orWhere('assigned_vehicle_id', $vehicle->id)
                ->get()
            : collect();

        return response()->json([
            'vehicle' => $vehicle,

            'drivers' => $availableDrivers,

            'operational_health' => $healthService->summarize($vehicle),

            'registration' => app(VehicleRegistrationService::class)->present($vehicle, $user),

            'odometer_correction' => app(VehicleOdometerCorrectionService::class)->present($vehicle, $user),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(
        Request $request,
        Vehicle $vehicle
    ) {
        $this->authorize('update', $vehicle);

        $user = $request->user();

        $vehicle->load('drivers');

        $hasWorkflowStatus = in_array(
            $vehicle->status,
            Vehicle::WORKFLOW_STATUSES,
            true
        );
        $hasWorkflowReadiness = in_array(
            $vehicle->readiness_status,
            Vehicle::WORKFLOW_READINESS_STATUSES,
            true
        );

        $oldAuditValues = [];

        /*
        |--------------------------------------------------------------------------
        | Fleet Manager
        |--------------------------------------------------------------------------
        */
        if ($user->hasRole('fleet_manager', 'it_admin')) {

            $vehicleSettings = $this->getVehicleSettings();
            $requirePlateNumber =
                (bool) $vehicleSettings['requirePlateNumber'];
            $requireDepartment =
                (bool) ($vehicleSettings['requireDepartment'] ?? false);
            $powertrainType = $request->string('powertrain_type')->toString();
            $usesLiquidFuel = in_array(
                $powertrainType,
                ['gasoline', 'diesel', 'hybrid', 'plug_in_hybrid'],
                true
            );
            $supportsBatteryHealth = in_array($powertrainType, ['electric', 'plug_in_hybrid'], true);
            $isMotorcycle = $request->string('vehicle_type')->toString() === 'Motorcycle';
            $allowedFuelTypes = match ($powertrainType) {
                'diesel' => ['Diesel'],
                'gasoline' => ['Gasoline', 'Premium Gasoline'],
                'electric' => ['Electric'],
                default => ['Diesel', 'Gasoline', 'Premium Gasoline'],
            };
            $registrationService = app(VehicleRegistrationService::class);
            $request->merge(Arr::only(
                $registrationService->normalize($request->all()),
                Vehicle::REGISTRATION_IDENTIFIER_FIELDS,
            ));

            $validator = Validator::make(
                $request->all(),
                [
                    'plate_number' => [
                        $requirePlateNumber
                            ? 'required'
                            : 'nullable',
                        'string',
                        'max:255',
                        Rule::unique(
                            'vehicles',
                            'plate_number'
                        )->ignore($vehicle->id),
                    ],
                    'vehicle_type' => [
                        'required',
                        Rule::in(Vehicle::TYPE_OPTIONS),
                    ],
                    'vehicle_condition' => [
                        'sometimes',
                        'nullable',
                        Rule::in(array_keys(Vehicle::CONDITION_LABELS)),
                    ],
                    'lto_vehicle_category' => [
                        'nullable',
                        Rule::in(Vehicle::LTO_VEHICLE_CATEGORIES),
                    ],
                    'department' => [
                        $requireDepartment
                            ? 'required'
                            : 'nullable',
                        Rule::in([
                            'Emergency',
                            'Outpatient',
                            'Laboratory',
                            'Facilities',
                            'Admin',
                            'Logistics',
                        ]),
                    ],
                    /*
                    |--------------------------------------------------------------------------
                    | Brand / Model
                    |--------------------------------------------------------------------------
                    | Wala sila currently sa Edit Vehicle form,
                    | kaya hindi sila dapat required sa update.
                    |--------------------------------------------------------------------------
                    */
                    'brand' => [
                        'sometimes',
                        'string',
                        'max:255',
                    ],
                    'model' => [
                        'sometimes',
                        'string',
                        'max:255',
                    ],
                    'purchase_date' => [
                        'sometimes',
                        'nullable',
                        'date',
                    ],
                    'acquisition_date' => [
                        'sometimes',
                        'nullable',
                        'date',
                    ],
                    'insurance_expiry' => [
                        'sometimes',
                        'nullable',
                        'date',
                    ],
                    'capacity' => [
                        'required',
                        'integer',
                        'min:0',
                    ],
                    'powertrain_type' => [
                        'required',
                        Rule::in(
                            $isMotorcycle
                                ? Vehicle::MOTORCYCLE_POWERTRAIN_TYPES
                                : array_keys(Vehicle::POWERTRAIN_LABELS)
                        ),
                    ],
                    'fuel_type' => [
                        Rule::requiredIf($usesLiquidFuel),
                        'nullable',
                        Rule::in($allowedFuelTypes),
                    ],
                    'tank_capacity' => [
                        Rule::requiredIf($usesLiquidFuel),
                        'nullable',
                        'numeric',
                        'min:0.01',
                    ],
                    'battery_capacity_kwh' => [
                        'sometimes',
                        'nullable',
                        'numeric',
                        'min:0',
                    ],
                    'battery_level_percent' => [
                        'sometimes',
                        'nullable',
                        'numeric',
                        'between:0,100',
                    ],
                    'estimated_range_km' => [
                        'sometimes',
                        'nullable',
                        'numeric',
                        'min:0',
                    ],
                    'charging_port_type' => [
                        'sometimes',
                        'nullable',
                        'string',
                        'max:100',
                    ],
                    'battery_health_percent' => [
                        Rule::prohibitedIf(! $supportsBatteryHealth),
                        'nullable',
                        'numeric',
                        'between:0,100',
                    ],
                    'battery_last_inspection_date' => [
                        Rule::prohibitedIf(! $supportsBatteryHealth),
                        'nullable',
                        'date',
                    ],
                    'engine_displacement_cc' => [
                        Rule::prohibitedIf(! $isMotorcycle || $powertrainType === 'electric'),
                        'nullable',
                        'integer',
                        'min:0',
                    ],
                    'transmission_type' => [
                        'nullable',
                        Rule::in(Vehicle::TRANSMISSION_TYPES),
                    ],
                    'helmet_available' => [
                        Rule::prohibitedIf(! $isMotorcycle),
                        'nullable',
                        'boolean',
                    ],
                    'cargo_box_available' => [
                        Rule::prohibitedIf(! $isMotorcycle),
                        'nullable',
                        'boolean',
                    ],
                    'cargo_capacity_kg' => [
                        Rule::prohibitedIf(! $isMotorcycle),
                        'nullable',
                        'numeric',
                        'min:0',
                    ],
                    /*
                    |--------------------------------------------------------------------------
                    | Fuel + Odometer
                    |--------------------------------------------------------------------------
                    | Hindi sila galing sa Vehicle Edit form.
                    | Existing values remain unchanged.
                    |--------------------------------------------------------------------------
                    */
                    'current_fuel' => [
                        'sometimes',
                        'numeric',
                        'min:0',
                    ],
                    'current_odometer' => [
                        'sometimes',
                        'numeric',
                        'min:0',
                        'max:'.VehicleOdometerService::MAX_READING_KM,
                        'decimal:0,2',
                    ],
                    'status' => [
                        Rule::prohibitedIf($hasWorkflowStatus),
                        'sometimes',
                        Rule::in(Vehicle::MANUAL_STATUSES),
                    ],
                    'readiness_status' => [
                        Rule::prohibitedIf($hasWorkflowReadiness),
                        'sometimes',
                        'nullable',
                        Rule::in(Vehicle::MANUAL_READINESS_STATUSES),
                    ],
                    'assigned_driver_id' => [
                        'nullable',
                        'exists:drivers,id',
                    ],
                    'capabilities' => ['sometimes', 'array'],
                    'capabilities.*' => [
                        'integer',
                        Rule::exists((new VehicleCapability)->getTable(), 'id'),
                    ],
                    'notes' => [
                        'nullable',
                        'string',
                    ],
                ]
            );

            $validator->addRules($registrationService->rules($request->all(), $vehicle, $powertrainType, true));
            $validator->setCustomMessages($registrationService->messages());

            $submittedFields = $request->all();
            $conditionSubmitted = array_key_exists('vehicle_condition', $submittedFields);
            $acquisitionDateSubmitted = array_key_exists('acquisition_date', $submittedFields);

            $validator->after(function ($validator) use (
                $request,
                $vehicle,
                $conditionSubmitted,
                $acquisitionDateSubmitted,
            ): void {
                if (! $conditionSubmitted && ! $acquisitionDateSubmitted) {
                    return;
                }

                $finalCondition = $conditionSubmitted
                    ? $request->input('vehicle_condition')
                    : $vehicle->vehicle_condition;
                $finalAcquisitionDate = $acquisitionDateSubmitted
                    ? $request->input('acquisition_date')
                    : $vehicle->acquisition_date;
                $hasCondition = filled($finalCondition);
                $hasAcquisitionDate = filled($finalAcquisitionDate);
                $hadCompletePair = filled($vehicle->vehicle_condition)
                    && $vehicle->acquisition_date !== null;

                if ($hadCompletePair && ! $hasCondition && ! $hasAcquisitionDate) {
                    $message = 'Recorded vehicle acquisition information cannot be cleared.';
                    $validator->errors()->add('vehicle_condition', $message);
                    $validator->errors()->add('acquisition_date', $message);

                    return;
                }

                if (! $hasCondition && $hasAcquisitionDate) {
                    $validator->errors()->add(
                        'vehicle_condition',
                        'Vehicle condition is required when an acquisition date is recorded.'
                    );
                }

                if ($hasCondition && ! $hasAcquisitionDate) {
                    $validator->errors()->add(
                        'acquisition_date',
                        'Acquisition date is required when a vehicle condition is recorded.'
                    );
                }
            });

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please check the vehicle information.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $validated = $validator->validated();

            if (array_key_exists('battery_health_percent', $validated)) {
                $validated['battery_health_updated_at'] = $validated['battery_health_percent'] === null
                    ? null
                    : now();
            }

            if (! $isMotorcycle) {
                $validated = array_merge($validated, [
                    'engine_displacement_cc' => null,
                    'helmet_available' => null,
                    'cargo_box_available' => null,
                    'cargo_capacity_kg' => null,
                ]);
            } elseif ($powertrainType === 'electric') {
                $validated['engine_displacement_cc'] = null;
            }
            /*
            |--------------------------------------------------------------------------
            | Tank Capacity Safety
            |--------------------------------------------------------------------------
            | Vehicle Edit does not submit current_fuel.
            | Compare against the vehicle's existing fuel value instead.
            |--------------------------------------------------------------------------
            */
            if (
                isset($validated['tank_capacity']) &&
                $vehicle->current_fuel !== null &&
                (float) $validated['tank_capacity'] <
                    (float) $vehicle->current_fuel
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tank capacity cannot be lower than the vehicle\'s current fuel level.',
                ], 422);
            }

            $driverFieldProvided =
                array_key_exists(
                    'assigned_driver_id',
                    $validated
                );

            $driverId =
                $validated['assigned_driver_id']
                ?? null;

            $capabilityIds = $validated['capabilities'] ?? null;

            unset(
                $validated['assigned_driver_id'],
                $validated['capabilities']
            );

            $registrationReason = $validated['registration_change_reason'] ?? null;
            unset($validated['registration_change_reason']);

            $result = DB::transaction(function () use (
                $vehicle,
                $validated,
                $capabilityIds,
                $driverFieldProvided,
                $driverId,
                $registrationService,
                $registrationReason,
                $user,
            ): array {
                $vehicle = $this->lockVehicleForGenericUpdate(
                    $vehicle,
                    $validated
                );
                $oldAuditValues = $this->getVehicleAuditValues($vehicle);
                $registrationBefore = $registrationService->snapshot($vehicle);
                $registrationService->assertChangesAllowed(
                    $registrationBefore,
                    [...$validated, 'registration_change_reason' => $registrationReason],
                );
                $validated = $registrationService->applyReview($registrationBefore, $validated, $user);

                if (
                    isset($validated['tank_capacity']) &&
                    $vehicle->current_fuel !== null &&
                    (float) $validated['tank_capacity'] < (float) $vehicle->current_fuel
                ) {
                    throw ValidationException::withMessages([
                        'tank_capacity' => 'Tank capacity cannot be lower than the vehicle\'s current fuel level.',
                    ]);
                }

                $vehicle->update($validated);

                $registrationService->audit(
                    $vehicle,
                    $registrationBefore,
                    $registrationService->snapshot($vehicle),
                    $registrationReason,
                );

                if ($capabilityIds !== null) {
                    $vehicle->capabilities()->sync($capabilityIds);
                }

                if ($driverFieldProvided) {
                    Driver::where('assigned_vehicle_id', $vehicle->id)
                        ->update(['assigned_vehicle_id' => null]);

                    if ($driverId) {
                        Driver::where('id', $driverId)
                            ->update(['assigned_vehicle_id' => $vehicle->id]);
                    }
                }

                return [
                    'vehicle' => $vehicle,
                    'oldAuditValues' => $oldAuditValues,
                ];
            });

            $vehicle = $result['vehicle'];
            $oldAuditValues = $result['oldAuditValues'];
        }

        /*
        |--------------------------------------------------------------------------
        | Dispatcher
        |--------------------------------------------------------------------------
        */
        elseif ($user->hasRole('dispatcher')) {

            $validated =
                $request->validate([
                    'status' => [
                        Rule::prohibitedIf($hasWorkflowStatus),
                        'sometimes',
                        Rule::in(Vehicle::MANUAL_STATUSES),
                    ],
                    'readiness_status' => [
                        Rule::prohibitedIf($hasWorkflowReadiness),
                        'sometimes',
                        'nullable',
                        Rule::in(Vehicle::MANUAL_READINESS_STATUSES),
                    ],
                    'current_fuel' => [
                        'sometimes',
                        'numeric',
                        'min:0',
                    ],
                    'current_odometer' => [
                        'sometimes',
                        'numeric',
                        'min:0',
                        'max:'.VehicleOdometerService::MAX_READING_KM,
                        'decimal:0,2',
                    ],
                    'notes' => [
                        'sometimes',
                        'nullable',
                        'string',
                    ],
                ]);

            if (
                isset($validated['current_fuel']) &&
                $vehicle->tank_capacity !== null &&
                (float) $validated['current_fuel'] >
                    (float) $vehicle->tank_capacity
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Current fuel cannot exceed tank capacity.',
                ], 422);
            }

            if (empty($validated)) {
                abort(
                    403,
                    'You do not have permission to modify these vehicle fields.'
                );
            }

            $result = DB::transaction(function () use ($vehicle, $validated): array {
                $vehicle = $this->lockVehicleForGenericUpdate(
                    $vehicle,
                    $validated
                );
                $oldAuditValues = $this->getVehicleAuditValues($vehicle);

                if (
                    isset($validated['current_fuel']) &&
                    $vehicle->tank_capacity !== null &&
                    (float) $validated['current_fuel'] > (float) $vehicle->tank_capacity
                ) {
                    throw ValidationException::withMessages([
                        'current_fuel' => 'Current fuel cannot exceed tank capacity.',
                    ]);
                }

                $vehicle->update($validated);

                return [
                    'vehicle' => $vehicle,
                    'oldAuditValues' => $oldAuditValues,
                ];
            });

            $vehicle = $result['vehicle'];
            $oldAuditValues = $result['oldAuditValues'];
        }

        /*
        |--------------------------------------------------------------------------
        | Maintenance
        |--------------------------------------------------------------------------
        */
        elseif ($user->hasRole('maintenance')) {

            $validated =
                $request->validate([
                    'status' => [
                        Rule::prohibitedIf($hasWorkflowStatus),
                        'sometimes',
                        Rule::in(Vehicle::MANUAL_STATUSES),
                    ],
                    'readiness_status' => [
                        Rule::prohibitedIf($hasWorkflowReadiness),
                        'sometimes',
                        'nullable',
                        Rule::in(Vehicle::MANUAL_READINESS_STATUSES),
                    ],
                    'current_odometer' => [
                        'sometimes',
                        'numeric',
                        'min:0',
                        'max:'.VehicleOdometerService::MAX_READING_KM,
                        'decimal:0,2',
                    ],
                    'battery_health_percent' => [
                        'sometimes',
                        'nullable',
                        'numeric',
                        'between:0,100',
                        Rule::prohibitedIf(! $vehicle->supportsExternalCharging()),
                    ],
                    'battery_last_inspection_date' => [
                        'sometimes',
                        'nullable',
                        'date',
                        Rule::prohibitedIf(! $vehicle->supportsExternalCharging()),
                    ],
                    'notes' => [
                        'sometimes',
                        'nullable',
                        'string',
                    ],
                ]);

            if (empty($validated)) {
                abort(
                    403,
                    'You do not have permission to modify these vehicle fields.'
                );
            }

            if (array_key_exists('battery_health_percent', $validated)) {
                $validated['battery_health_updated_at'] = $validated['battery_health_percent'] === null
                    ? null
                    : now();
            }

            $result = DB::transaction(function () use ($vehicle, $validated): array {
                $vehicle = $this->lockVehicleForGenericUpdate(
                    $vehicle,
                    $validated
                );
                $oldAuditValues = $this->getVehicleAuditValues($vehicle);
                $vehicle->update($validated);

                return [
                    'vehicle' => $vehicle,
                    'oldAuditValues' => $oldAuditValues,
                ];
            });

            $vehicle = $result['vehicle'];
            $oldAuditValues = $result['oldAuditValues'];
        } else {
            abort(403);
        }

        $vehicle =
            $vehicle
                ->fresh()
                ->load('drivers');

        $newAuditValues =
            $this->getVehicleAuditValues(
                $vehicle
            );

        $changedOldValues = [];
        $changedNewValues = [];

        foreach (
            $newAuditValues as $field => $newValue
        ) {
            $oldValue =
                $oldAuditValues[$field]
                ?? null;

            if (
                (string) $oldValue !==
                (string) $newValue
            ) {
                $changedOldValues[$field] =
                    $oldValue;

                $changedNewValues[$field] =
                    $newValue;
            }
        }

        if (! empty($changedNewValues)) {
            $action = 'Updated';

            if (
                array_key_exists(
                    'battery_health_percent',
                    $changedNewValues
                ) ||
                array_key_exists(
                    'battery_last_inspection_date',
                    $changedNewValues
                )
            ) {
                $action = 'Battery Health Updated';
            } elseif (
                array_key_exists(
                    'assigned_driver_id',
                    $changedNewValues
                )
            ) {
                if (
                    $changedNewValues[
                        'assigned_driver_id'
                    ] === null
                ) {
                    $action =
                        'Driver Unassigned';
                } elseif (
                    $changedOldValues[
                        'assigned_driver_id'
                    ] === null
                ) {
                    $action =
                        'Driver Assigned';
                } else {
                    $action =
                        'Driver Reassigned';
                }
            } elseif (
                array_key_exists(
                    'status',
                    $changedNewValues
                )
            ) {
                $action =
                    'Status Changed';
            }

            $description = match ($action) {
                'Driver Assigned' => "Assigned a driver to vehicle {$vehicle->plate_number}.",
                'Driver Unassigned' => "Unassigned the driver from vehicle {$vehicle->plate_number}.",
                'Driver Reassigned' => "Reassigned the driver for vehicle {$vehicle->plate_number}.",
                'Status Changed' => "Changed the status of vehicle {$vehicle->plate_number}.",
                'Battery Health Updated' => "Recorded manual battery health information for vehicle {$vehicle->plate_number}.",
                default => "Updated vehicle {$vehicle->plate_number}.",
            };

            AuditLogService::log(
                module: 'Vehicle Management',
                action: $action,
                description: $description,
                record: $vehicle,
                oldValues: $changedOldValues,
                newValues: $changedNewValues
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Vehicle updated successfully.',
            'vehicle' => $vehicle->fresh()->load('drivers'),
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function archive(
        Request $request,
        Vehicle $vehicle
    ) {
        $this->authorize('archive', $vehicle);

        if ($vehicle->archived_at) {
            return response()->json([
                'success' => false,
                'message' => 'Vehicle is already archived.',
            ], 422);
        }

        if ($vehicle->status === 'On Trip') {
            return response()->json([
                'success' => false,
                'message' => 'A vehicle currently on a trip cannot be archived.',
            ], 422);
        }

        $vehicle->load('drivers');

        $oldValues = $this->getVehicleAuditValues($vehicle);

        DB::transaction(function () use (
            $vehicle,
            $request,
            $oldValues
        ) {
            $vehicle->update([
                'archived_at' => now(),
                'archived_by' => $request->user()->id,
            ]);

            Driver::where(
                'assigned_vehicle_id',
                $vehicle->id
            )->update([
                'assigned_vehicle_id' => null,
            ]);

            $vehicle->refresh();

            AuditLogService::log(
                module: 'Vehicle Management',
                action: 'Archived',
                description: "Archived vehicle {$vehicle->plate_number}.",
                record: $vehicle,
                oldValues: $oldValues,
                newValues: [
                    'archived_at' => $vehicle->archived_at?->toDateTimeString(),
                    'archived_by' => $request->user()->id,
                    'assigned_driver_id' => null,
                ]
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Vehicle archived successfully.',
        ]);
    }

    public function restore(
        Request $request,
        Vehicle $vehicle
    ) {
        $this->authorize('restore', $vehicle);

        if (! $vehicle->archived_at) {
            return response()->json([
                'success' => false,
                'message' => 'Vehicle is not archived.',
            ], 422);
        }

        $oldValues = [
            'archived_at' => $vehicle->archived_at?->toDateTimeString(),
            'archived_by' => $vehicle->archived_by,
        ];

        $vehicle->update([
            'archived_at' => null,
            'archived_by' => null,
        ]);

        AuditLogService::log(
            module: 'Vehicle Management',
            action: 'Restored',
            description: "Restored vehicle {$vehicle->plate_number}.",
            record: $vehicle,
            oldValues: $oldValues,
            newValues: [
                'archived_at' => null,
                'archived_by' => null,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Vehicle restored successfully.',
            'vehicle' => $vehicle->fresh()->load('drivers'),
        ]);
    }

    public function bulkArchive(Request $request)
    {
        $this->authorize('archiveAny', Vehicle::class);

        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:vehicles,id',
        ]);

        $vehicles = Vehicle::with('drivers')
            ->whereIn('id', $request->ids)
            ->whereNull('archived_at')
            ->get();

        DB::transaction(function () use (
            $vehicles,
            $request
        ) {
            foreach ($vehicles as $vehicle) {

                if ($vehicle->status === 'On Trip') {
                    continue;
                }

                $oldValues =
                    $this->getVehicleAuditValues($vehicle);

                $vehicle->update([
                    'archived_at' => now(),
                    'archived_by' => $request->user()->id,
                ]);

                Driver::where(
                    'assigned_vehicle_id',
                    $vehicle->id
                )->update([
                    'assigned_vehicle_id' => null,
                ]);

                AuditLogService::log(
                    module: 'Vehicle Management',
                    action: 'Archived',
                    description: "Archived vehicle {$vehicle->plate_number}.",
                    record: $vehicle,
                    oldValues: $oldValues,
                    newValues: [
                        'archived_at' => $vehicle->archived_at?->toDateTimeString(),
                        'archived_by' => $request->user()->id,
                        'assigned_driver_id' => null,
                    ]
                );
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Selected vehicles archived successfully.',
        ]);
    }

    public function stats(
        Request $request
    ) {
        $this->authorize(
            'viewAny',
            Vehicle::class
        );

        $user =
            $request->user();

        $baseQuery =
            $this->applyVehicleVisibility(
                Vehicle::query(),
                $user
            )->whereNull('archived_at');

        return response()->json([
            'total' => (clone $baseQuery)
                ->count(),
            'available' => (clone $baseQuery)
                ->where(
                    'status',
                    'Available'
                )
                ->count(),
            'on_trip' => (clone $baseQuery)
                ->where(
                    'status',
                    'On Trip'
                )
                ->count(),
            'maintenance' => (clone $baseQuery)
                ->where(
                    'status',
                    'Maintenance'
                )
                ->count(),
            'out_of_service' => (clone $baseQuery)
                ->where(
                    'status',
                    'Out of Service'
                )
                ->count(),
        ]);
    }

    public function available(
        Request $request
    ) {
        $this->authorize(
            'viewAny',
            Vehicle::class
        );

        $query =
            Vehicle::with('drivers');

        $query =
            $this->applyVehicleVisibility(
                $query,
                $request->user()
            )->whereNull('archived_at');

        $vehicles =
            $query
                ->where(
                    'status',
                    'Available'
                )
                ->orderBy('brand')
                ->orderBy('model')
                ->get([
                    'id',
                    'brand',
                    'model',
                    'vehicle_type',
                    'lto_vehicle_category',
                    'department',
                    'fuel_type',
                    'powertrain_type',
                    'tank_capacity',
                    'current_fuel',
                    'current_odometer',
                    'battery_capacity_kwh',
                    'battery_level_percent',
                    'estimated_range_km',
                    'charging_port_type',
                    'status',
                    'readiness_status',
                ]);

        return response()->json(
            $vehicles
        );
    }

    public function capabilities()
    {
        $this->authorize('viewAny', Vehicle::class);

        return response()->json([
            'capabilities' => VehicleCapability::query()
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'description']),
        ]);
    }

    private function lockVehicleForGenericUpdate(
        Vehicle $vehicle,
        array &$validated
    ): Vehicle {
        $vehicle = Vehicle::query()
            ->with('drivers')
            ->lockForUpdate()
            ->findOrFail($vehicle->id);

        if (in_array($vehicle->status, Vehicle::WORKFLOW_STATUSES, true)) {
            unset($validated['status']);
        }

        if (in_array($vehicle->readiness_status, Vehicle::WORKFLOW_READINESS_STATUSES, true)) {
            unset($validated['readiness_status']);
        }

        /*
         * The current odometer is never mass-assigned: an authorized edit may record a newer
         * reading, but it cannot silently lower the authoritative value.
         */
        if (array_key_exists('current_odometer', $validated)) {
            $reading = $validated['current_odometer'];
            unset($validated['current_odometer']);

            if ($reading !== null) {
                $previous = (float) $vehicle->current_odometer;
                $outcome = app(VehicleOdometerService::class)->record($vehicle, $reading, now(), 'vehicle_update', 'current_odometer');

                if ($outcome === 'advanced') {
                    AuditLogService::log(
                        module: 'Vehicle Management',
                        action: 'Odometer Updated',
                        description: "Recorded a newer odometer reading for vehicle #{$vehicle->id}.",
                        record: $vehicle,
                        oldValues: ['current_odometer' => $previous],
                        newValues: ['current_odometer' => (float) $vehicle->current_odometer, 'odometer_source' => 'vehicle_update'],
                    );
                }
            }
        }

        return $vehicle;
    }

    private function applyVehicleVisibility(
        $query,
        $user
    ) {
        /*
        |--------------------------------------------------------------------------
        | Driver - Assigned Vehicle Only
        |--------------------------------------------------------------------------
        |
        | Drivers may only see the vehicle currently assigned to
        | their Driver profile.
        |--------------------------------------------------------------------------
        */
        if ($user->hasRole('driver')) {
            $driver =
                $user->driverProfile;

            if (
                $driver &&
                $driver->assigned_vehicle_id
            ) {
                $query->where(
                    'vehicles.id',
                    $driver->assigned_vehicle_id
                );
            } else {
                /*
                |--------------------------------------------------------------------------
                | Driver Has No Assigned Vehicle
                |--------------------------------------------------------------------------
                |
                | Return zero vehicles instead of exposing the full fleet.
                |--------------------------------------------------------------------------
                */
                $query->whereRaw('1 = 0');
            }
        }

        return $query;
    }

    private function getVehicleAuditValues(
        Vehicle $vehicle
    ): array {
        $vehicle->loadMissing(['drivers', 'capabilities']);

        $driver =
            $vehicle->drivers->first();

        return [
            'plate_number' => $vehicle->plate_number,

            'vehicle_type' => $vehicle->vehicle_type,

            'vehicle_condition' => $vehicle->vehicle_condition,

            'acquisition_date' => $vehicle->acquisition_date?->format('Y-m-d'),

            'lto_vehicle_category' => $vehicle->lto_vehicle_category,

            'department' => $vehicle->department,

            'brand' => $vehicle->brand,

            'model' => $vehicle->model,

            'purchase_date' => $vehicle->purchase_date?->format('Y-m-d'),

            'capacity' => $vehicle->capacity,

            'fuel_type' => $vehicle->fuel_type,

            'powertrain_type' => $vehicle->powertrain_type,

            'tank_capacity' => $vehicle->tank_capacity,

            'current_fuel' => $vehicle->current_fuel,

            'current_odometer' => $vehicle->current_odometer,

            'battery_capacity_kwh' => $vehicle->battery_capacity_kwh,

            'battery_level_percent' => $vehicle->battery_level_percent,

            'estimated_range_km' => $vehicle->estimated_range_km,

            'charging_port_type' => $vehicle->charging_port_type,

            'battery_health_percent' => $vehicle->battery_health_percent,

            'battery_health_updated_at' => $vehicle->battery_health_updated_at?->toIso8601String(),

            'battery_last_inspection_date' => $vehicle->battery_last_inspection_date?->format('Y-m-d'),

            'engine_displacement_cc' => $vehicle->engine_displacement_cc,

            'transmission_type' => $vehicle->transmission_type,

            'helmet_available' => $vehicle->helmet_available,

            'cargo_box_available' => $vehicle->cargo_box_available,

            'cargo_capacity_kg' => $vehicle->cargo_capacity_kg,

            'registration_expiry' => $vehicle->registration_expiry?->format('Y-m-d'),

            'status' => $vehicle->status,

            'readiness_status' => $vehicle->readiness_status,

            'capabilities' => $vehicle->capabilities->pluck('slug')->sort()->values()->implode(', '),

            'assigned_driver_id' => $driver?->id,
        ];
    }
}

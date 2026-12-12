<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\FinanceExpense;
use App\Models\FleetSetting;
use App\Models\FuelLog;
use App\Models\Vehicle;
use App\Services\AuditLogService;
use App\Services\FleetNotificationService;
use App\Services\FuelEfficiencyService;
use App\Services\FuelPeriodComparisonService;
use App\Services\VehicleOdometerService;
use App\Support\ClientSafeError;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class FuelLogController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private FuelEfficiencyService $fuelEfficiencyService) {}

    /**
     * Display a listing of fuel records.
     */
    private function getFuelSettings(): array
    {
        $record = FleetSetting::query()
            ->latest('id')
            ->first();

        $settings = $record?->settings ?? [];
        $fuelSettings = $settings['fuel'] ?? [];

        $fuelStations = is_array(
            $fuelSettings['fuelStations'] ?? null
        )
            ? $fuelSettings['fuelStations']
            : [];

        $fuelStations = collect($fuelStations)
            ->map(function ($station) {
                return [
                    'id' => (string) ($station['id'] ?? ''),
                    'name' => trim(
                        (string) ($station['name'] ?? '')
                    ),
                    // Fuel stations are always contractual.
                    'contractType' => 'Contractual',
                    'active' => ($station['active'] ?? true) !== false,
                ];
            })
            ->filter(function ($station) {
                return $station['id'] !== '' &&
                    $station['name'] !== '';
            })
            ->values()
            ->all();

        return [
            'requireOdometer' => $fuelSettings['requireOdometer'] ?? true,

            'requireStation' => $fuelSettings['requireStation'] ?? false,

            'highCostAlert' => max(
                0,
                (float) (
                    $fuelSettings['highCostAlert']
                    ?? 5000
                )
            ),

            'fuelStations' => $fuelStations,
        ];
    }

    public function page(Request $request)
    {
        $user = $request->user();
        $this->authorize(
            'viewAny',
            FuelLog::class
        );
        $fuelPermissions = [
            'role' => $user->role,
            'canView' => $user->can(
                'viewAny',
                FuelLog::class
            ),
            'canCreate' => $user->can(
                'create',
                FuelLog::class
            ),
            'canUpdate' => $user->hasPermission('fuel.update'),
            /*
            |--------------------------------------------------------------------------
            | Fuel logs are intentionally non-deletable
            |--------------------------------------------------------------------------
            */
            'canDelete' => false,
            'canBulkDelete' => false,
            'isDriver' => $user->hasRole(
                'driver'
            ),
            'viewOnly' => ! $user->hasPermission('fuel.create'),
        ];

        return view(
            'fuel.index',
            compact('fuelPermissions')
        );
    }

    public function index(Request $request, FuelPeriodComparisonService $periodComparisonService)
    {
        $this->authorize('viewAny', FuelLog::class);

        $user = $request->user();
        $asOf = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $driverId = null;

        $fuelSettings =
            $this->getFuelSettings();

        $highCostAlert =
            $fuelSettings['highCostAlert'];

        $query = FuelLog::with([
            'vehicle',
            'driver:id,first_name,last_name',
        ]);
        /*
        |--------------------------------------------------------------------------
        | Driver Scope
        |--------------------------------------------------------------------------
        */
        if ($user->hasRole('driver')) {
            $driverId =
                $user->driverProfile?->id;

            if ($driverId) {
                $query->where(
                    'driver_id',
                    $driverId
                );
            } else {
                $query->whereRaw('1 = 0');
            }
        }
        $fuelLogs = $query
            ->orderBy('date', 'desc')
            ->orderBy('refuel_time', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($fuelLog) use ($highCostAlert) {
                $cost =
                    (float) $fuelLog->cost;

                $fuelLog->setAttribute(
                    'high_cost_alert',
                    $highCostAlert > 0 &&
                    $cost >= $highCostAlert
                );

                $fuelLog->setAttribute(
                    'high_cost_threshold',
                    $highCostAlert
                );

                return $fuelLog;
            });

        $analysis = $this->fuelEfficiencyService->analyzeWithComparisonContext($fuelLogs, $driverId);

        return response()->json([
            'fuelLogs' => $analysis['fuelLogs'],
            'efficiencySummary' => $analysis['summary'],
            'periodComparison' => $periodComparisonService->compare(
                $analysis['comparisonRecords'],
                $asOf,
                $user->hasRole('driver') ? 'own_records' : 'fleet'
            ),

            'settings' => [
                'high_cost_alert' => $highCostAlert,
            ],
        ]);
    }

    /**
     * Store a newly created fuel record.
     */
    public function store(Request $request)
    {
        $this->authorize('create', FuelLog::class);

        $user = $request->user();

        $isDriver = $user->hasRole('driver');

        $fuelSettings =
        $this->getFuelSettings();
        $requireOdometer =
            (bool) $fuelSettings['requireOdometer'];
        $requireStation =
            (bool) $fuelSettings['requireStation'];
        $fuelStations =
            $fuelSettings['fuelStations'] ?? [];

        $validator = Validator::make(
            $request->all(),
            [
                'vehicle_id' => $isDriver
                        ? ['nullable', 'exists:vehicles,id']
                        : ['required', 'exists:vehicles,id'],

                // Other roles may leave it out: the server then records the vehicle's assigned
                // driver, so roles without drivers.view never need driver details.
                'driver_id' => ['nullable', 'exists:drivers,id'],
                'fuel_amount' => [
                    'required',
                    'numeric',
                    'min:0.01',
                    'max:9999.99',
                    'decimal:0,2',
                ],
                'fill_type' => [
                    'nullable',
                    Rule::in(array_keys(FuelLog::FILL_TYPES)),
                ],
                'cost_per_liter' => [
                    'required',
                    'numeric',
                    'min:0.01',
                    'max:99999.99',
                    'decimal:0,2',
                ],
                /*'cost' => [
                    'nullable',
                    'numeric',
                    'min:0',
                ],*/
                'odometer' => VehicleOdometerService::rules($requireOdometer),
                'date' => [
                    'required',
                    'date_format:Y-m-d',
                    'before_or_equal:'.CarbonImmutable::now((string) config('app.timezone'))->toDateString(),
                ],
                'refuel_time' => [
                    'required',
                    'date_format:H:i',
                ],
                'fuel_type' => $isDriver
                        ? [
                            'nullable',
                            'in:Diesel,Gasoline,Premium Gasoline',
                        ]
                        : [
                            'required',
                            'in:Diesel,Gasoline,Premium Gasoline',
                        ],
                'fuel_station' => [
                    $requireStation
                        ? 'required'
                        : 'nullable',
                    'string',
                    'max:255',
                ],
                'receipt_number' => [
                    'nullable',
                    'string',
                    'max:40',
                ],
                'payment_method' => [
                    'nullable',
                    'in:Fleet Card,Cash,Company Account,Other',
                ],
                'notes' => [
                    'nullable',
                    'string',
                ],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check the fuel record information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $submittedStation = trim(
            (string) $request->input('fuel_station', '')
        );

        if (
            $submittedStation !== '' &&
            ! $this->isActiveFuelStation(
                $submittedStation,
                $fuelStations
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'The selected fuel station is invalid or inactive.',
                'errors' => [
                    'fuel_station' => [
                        'Please select an active contractual fuel station.',
                    ],
                ],
            ], 422);
        }

        if (
            $requireStation &&
            ! $this->isActiveFuelStation(
                $submittedStation,
                $fuelStations
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'A valid active contractual fuel station is required.',
                'errors' => [
                    'fuel_station' => [
                        'Please select an active contractual fuel station.',
                    ],
                ],
            ], 422);
        }

        try {
            $fuelLog = DB::transaction(function () use (
                $validator,
                $fuelSettings,
                $user
            ) {
                $validated = $validator->validated();

                if (
                    isset($validated['fuel_station']) &&
                    $validated['fuel_station'] !== null
                ) {
                    $validated['fuel_station'] = trim(
                        $validated['fuel_station']
                    );
                }
                /*
                |--------------------------------------------------------------------------
                | Driver Limited Access
                |--------------------------------------------------------------------------
                */
                if ($user->hasRole('driver')) {
                    $driverProfile =
                        $user->driverProfile;

                    if (! $driverProfile) {
                        throw new \Exception(
                            'Your account is not linked to a driver profile.'
                        );
                    }
                    if (
                        ! $driverProfile->assigned_vehicle_id
                    ) {
                        throw new \Exception(
                            'You do not have an assigned vehicle.'
                        );
                    }
                    $assignedVehicle =
                        Vehicle::lockForUpdate()
                            ->findOrFail(
                                $driverProfile
                                    ->assigned_vehicle_id
                            );

                    /*
                    |--------------------------------------------------------------------------
                    | Never trust Driver-supplied assignment data
                    |--------------------------------------------------------------------------
                    */
                    $validated['driver_id'] =
                        $driverProfile->id;
                    $validated['vehicle_id'] =
                        $assignedVehicle->id;
                    $validated['fuel_type'] =
                        $assignedVehicle->fuel_type;
                }

                $validated['fuel_number'] =
                    $this->generateFuelNumber();
                /*
                |--------------------------------------------------------------------------
                | Lock Vehicle
                |--------------------------------------------------------------------------
                */
                $vehicle = Vehicle::lockForUpdate()
                    ->findOrFail(
                        $validated['vehicle_id']
                    );

                if (! $user->hasRole('driver') && empty($validated['driver_id'])) {
                    $validated['driver_id'] = $this->assignedFuelDriverId($vehicle);
                }
                /*
                |--------------------------------------------------------------------------
                | Validate Vehicle Fuel Type
                |--------------------------------------------------------------------------
                |
                | Electric vehicles are not supported by this
                | liquid-fuel module.
                |
                */
                if (
                    ! $vehicle->supportsLiquidFuel()
                ) {
                    throw new \Exception(
                        'Electric vehicles cannot be processed by the fuel refueling module.'
                    );
                }
                /*
                |--------------------------------------------------------------------------
                | Prevent Invalid Fuel Type
                |--------------------------------------------------------------------------
                */
                $allowedFuelTypes = [
                    'Diesel',
                    'Gasoline',
                    'Premium Gasoline',
                ];

                if (
                    ! in_array(
                        $validated['fuel_type'],
                        $allowedFuelTypes,
                        true
                    )
                ) {
                    throw new \Exception(
                        'Invalid fuel type.'
                    );
                }

                $vehicleFuelFamily = FuelLog::fuelFamilyForVehicle($vehicle);

                if ($vehicleFuelFamily === null) {
                    throw new \Exception(
                        'The vehicle\'s fuel type is not recorded. Record it in Vehicle Management before adding fuel transactions.'
                    );
                }

                if (FuelLog::FUEL_FAMILIES[$validated['fuel_type']] !== $vehicleFuelFamily) {
                    throw new \Exception(
                        "{$validated['fuel_type']} cannot be recorded for a vehicle that uses {$vehicle->fuel_type}."
                    );
                }
                /*
                |--------------------------------------------------------------------------
                | Validate Fuel Capacity
                |--------------------------------------------------------------------------
                */
                $currentFuel = (float) $vehicle->current_fuel;
                $tankCapacity = (float) $vehicle->tank_capacity;
                $fuelAmount = (float) $validated['fuel_amount'];

                $newFuelLevel =
                    $currentFuel + $fuelAmount;

                if (
                    $tankCapacity <= 0
                ) {
                    throw new \Exception(
                        'Vehicle tank capacity is not configured.'
                    );
                }

                if (
                    $newFuelLevel > $tankCapacity
                ) {
                    throw new \Exception(
                        "Fuel amount exceeds the vehicle's available tank capacity."
                    );
                }
                /*
                |--------------------------------------------------------------------------
                | Validate Odometer
                |--------------------------------------------------------------------------
                */
                /*
                | Checked by VehicleOdometerService after the record is created, inside this
                | transaction, so a rejected reading leaves no partial changes.
                */
                /*
                |--------------------------------------------------------------------------
                | Calculate Total Cost
                |--------------------------------------------------------------------------
                */
                $calculatedCost = FuelLog::calculateCost(
                    $validated['fuel_amount'],
                    $validated['cost_per_liter'],
                );
                /*
                |--------------------------------------------------------------------------
                | Use server-calculated total cost
                |--------------------------------------------------------------------------
                */
                $validated['cost'] =
                    $calculatedCost;
                /*
                |--------------------------------------------------------------------------
                | Save Fuel Record
                |--------------------------------------------------------------------------
                */
                $fuelLog = FuelLog::create(
                    $validated
                );
                /*
                |--------------------------------------------------------------------------
                | Update Vehicle Current Fuel + Mileage
                |--------------------------------------------------------------------------
                */
                if (
                    isset($validated['odometer']) &&
                    $validated['odometer'] !== null
                ) {
                    app(VehicleOdometerService::class)->record(
                        $vehicle,
                        $validated['odometer'],
                        CarbonImmutable::parse($validated['date'].' '.$validated['refuel_time'], (string) config('app.timezone')),
                        'fuel_log',
                    );
                }

                $vehicle->update([
                    'current_fuel' => $newFuelLevel,
                ]);
                /*
                |--------------------------------------------------------------------------
                | Load Relationships
                |--------------------------------------------------------------------------
                */
                $fuelLog->load([
                    'vehicle',
                    'driver:id,first_name,last_name',
                ]);

                AuditLogService::log(
                    module: 'Fuel Management',
                    action: 'Created',
                    description: "Created fuel record {$fuelLog->fuel_number}.",
                    record: $fuelLog,
                    newValues: $this->getFuelAuditValues(
                        $fuelLog
                    )
                );

                $fuelLog->setAttribute(
                    'high_cost_alert',
                    $fuelSettings['highCostAlert'] > 0 &&
                    (float) $calculatedCost >= $fuelSettings['highCostAlert']
                );

                $fuelLog->setAttribute(
                    'high_cost_threshold',
                    $fuelSettings['highCostAlert']
                );

                return $fuelLog;
            });

            $threshold =
                (float) $fuelSettings['highCostAlert'];
            $fuelCost =
                (float) $fuelLog->cost;

            if (
                $threshold > 0 &&
                $fuelCost >= $threshold
            ) {
                $vehicleLabel = trim(
                    ($fuelLog->vehicle?->brand ?? '').
                    ' '.
                    ($fuelLog->vehicle?->model ?? '')
                );

                if ($vehicleLabel === '') {
                    $vehicleLabel = 'selected vehicle';
                }

                FleetNotificationService::createWhenEnabled(
                    'fuelHighCost',
                    'High Fuel Cost',
                    "Fuel record {$fuelLog->fuel_number} for {$vehicleLabel} reached ₱".
                    number_format($fuelCost, 2).
                    ', exceeding the configured ₱'.
                    number_format($threshold, 2).
                    ' alert threshold.',
                    false
                );
            }

            $fuelLog = $this->fuelEfficiencyService->enrich($fuelLog);

            return response()->json([
                'success' => true,
                'message' => 'Fuel record requested successfully.',
                'fuelLog' => $fuelLog,
            ], 201);

        } catch (\Exception $e) {
            $error = ClientSafeError::from($e, 422);

            return response()->json([
                'success' => false,
                'message' => $error->message,
            ], $error->status);
        }
    }

    /**
     * The vehicle's first assigned driver (by ID), recorded when the submitter sends no driver:
     * roles without drivers.view see only that the vehicle has one, never who it is.
     */
    private function assignedFuelDriverId(Vehicle $vehicle): int
    {
        $driverId = Driver::query()
            ->where('assigned_vehicle_id', $vehicle->id)
            ->orderBy('id')
            ->value('id');

        if ($driverId === null) {
            throw new \Exception('The selected vehicle has no assigned driver.');
        }

        return (int) $driverId;
    }

    /**
     * Display the specified fuel record.
     */
    public function show(FuelLog $fuelLog)
    {
        $this->authorize('view', $fuelLog);

        $fuelLog->load([
            'vehicle',
            'driver:id,first_name,last_name',
        ]);
        $fuelLog = $this->fuelEfficiencyService->enrich($fuelLog);

        return response()->json([
            'fuelLog' => $fuelLog,
        ]);
    }

    /**
     * Update the specified fuel record.
     *
     * Only transaction details that do not affect the vehicle's
     * recorded fuel balance and mileage can be edited.
     */
    public function update(Request $request, FuelLog $fuelLog)
    {
        $this->authorize('update', $fuelLog);

        $fuelSettings =
            $this->getFuelSettings();
        $requireStation =
            (bool) $fuelSettings['requireStation'];
        $fuelStations =
            $fuelSettings['fuelStations'] ?? [];

        /*
        | Transaction dates use the same Manila-time rule as new records: no future date. A legacy
        | record whose stored date is already in the future may keep that date unchanged (it is
        | never silently rewritten), but it cannot be moved to another future date.
        */
        $storedDate = $fuelLog->date?->format('Y-m-d');
        $manilaToday = CarbonImmutable::now((string) config('app.timezone'))->toDateString();

        $validator = Validator::make(
            $request->all(),
            [
                'date' => [
                    'required',
                    'date_format:Y-m-d',
                    function (string $attribute, mixed $value, \Closure $fail) use ($storedDate, $manilaToday): void {
                        if (is_string($value) && $value > $manilaToday && $value !== $storedDate) {
                            $fail('The transaction date cannot be in the future.');
                        }
                    },
                ],
                'refuel_time' => [
                    'required',
                    'date_format:H:i',
                ],
                'cost_per_liter' => [
                    'required',
                    'numeric',
                    'min:0.01',
                    'max:99999.99',
                    'decimal:0,2',
                ],
                'fuel_station' => [
                    $requireStation
                        ? 'required'
                        : 'nullable',
                    'string',
                    'max:255',
                ],
                'receipt_number' => [
                    'nullable',
                    'string',
                    'max:40',
                ],
                'payment_method' => [
                    'nullable',
                    'in:Fleet Card,Cash,Company Account,Other',
                ],
                'notes' => [
                    'nullable',
                    'string',
                ],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check the fuel record information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $submittedStation = trim(
            (string) $request->input('fuel_station', '')
        );
        $currentStation = trim(
            (string) $fuelLog->fuel_station
        );
        /*
        |--------------------------------------------------------------------------
        | Fuel Station Validation
        |--------------------------------------------------------------------------
        |
        | Active stations are required for new selections.
        | A historical record may retain its existing station after
        | the station is renamed or deactivated.
        |
        */
        if ($submittedStation !== '') {
            $isActiveStation =
                $this->isActiveFuelStation(
                    $submittedStation,
                    $fuelStations
                );

            $isExistingStation = $submittedStation === $currentStation;

            if (
                ! $isActiveStation &&
                ! $isExistingStation
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'The selected fuel station is invalid or inactive.',
                    'errors' => [
                        'fuel_station' => [
                            'Please select an active contractual fuel station.',
                        ],
                    ],
                ], 422);
            }
        }

        if (
            $requireStation &&
            $submittedStation === ''
        ) {
            return response()->json([
                'success' => false,
                'message' => 'A valid fuel station is required.',
                'errors' => [
                    'fuel_station' => [
                        'Please select a fuel station.',
                    ],
                ],
            ], 422);
        }

        try {
            $result = DB::transaction(function () use (
                $validator,
                $fuelLog
            ) {
                /*
                |--------------------------------------------------------------------------
                | Lock Fuel Record
                |--------------------------------------------------------------------------
                */
                $fuelLog = FuelLog::lockForUpdate()
                    ->findOrFail($fuelLog->id);

                /*
                | A fuel record that is the source of a submitted Finance expense stays as Finance
                | received it. The expense row is locked after the fuel record, in the same order
                | the Finance workflow uses.
                */
                $financeExpense = FinanceExpense::query()
                    ->where('source_fuel_log_id', $fuelLog->id)
                    ->lockForUpdate()
                    ->first();

                if ($financeExpense?->locksSourceFuelLog() === true) {
                    throw new \RuntimeException('This fuel record is the source of a Finance expense that has been submitted. It cannot be edited unless Finance returns the expense for correction.');
                }

                $oldAuditValues =
                    $this->getFuelAuditValues(
                        $fuelLog
                    );

                $validated = $validator->validated();

                if (
                    isset($validated['fuel_station']) &&
                    $validated['fuel_station'] !== null
                ) {
                    $validated['fuel_station'] = trim(
                        $validated['fuel_station']
                    );
                }

                $previousCost =
                    (float) $fuelLog->cost;

                /*
                |--------------------------------------------------------------------------
                | Recalculate Total Cost
                |--------------------------------------------------------------------------
                |
                | Quantity is preserved from the original transaction.
                | Only Cost/L can be edited.
                |
                */
                $calculatedCost = FuelLog::calculateCost(
                    $fuelLog->fuel_amount,
                    $validated['cost_per_liter'],
                );

                $validated['cost'] =
                    $calculatedCost;

                /*
                |--------------------------------------------------------------------------
                | Update Fuel Transaction
                |--------------------------------------------------------------------------
                |
                | vehicle_id
                | driver_id
                | fuel_type
                | fuel_amount
                | odometer
                | fuel_number
                |
                | are intentionally NOT changed.
                |
                */
                $fuelLog->update($validated);

                $fuelLog->refresh();

                $newAuditValues =
                    $this->getFuelAuditValues(
                        $fuelLog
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
                    AuditLogService::log(
                        module: 'Fuel Management',
                        action: 'Updated',
                        description: "Updated fuel record {$fuelLog->fuel_number}.",
                        record: $fuelLog,
                        oldValues: $changedOldValues,
                        newValues: $changedNewValues
                    );
                }

                $fuelLog->load([
                    'vehicle',
                    'driver:id,first_name,last_name',
                ]);

                return [
                    'fuelLog' => $fuelLog,
                    'previousCost' => $previousCost,
                ];
            });
            $fuelLogResult =
                $result['fuelLog'];
            $previousCost =
                (float) $result['previousCost'];
            $threshold =
                (float) $fuelSettings['highCostAlert'];
            $newCost =
                (float) $fuelLogResult->cost;

            if (
                $threshold > 0 &&
                $previousCost < $threshold &&
                $newCost >= $threshold
            ) {
                $vehicleLabel = trim(
                    ($fuelLogResult->vehicle?->brand ?? '').
                    ' '.
                    ($fuelLogResult->vehicle?->model ?? '')
                );

                if ($vehicleLabel === '') {
                    $vehicleLabel = 'selected vehicle';
                }

                FleetNotificationService::createWhenEnabled(
                    'fuelHighCost',
                    'High Fuel Cost',
                    "Fuel record {$fuelLogResult->fuel_number} for {$vehicleLabel} reached ₱".
                    number_format($newCost, 2).
                    ', exceeding the configured ₱'.
                    number_format($threshold, 2).
                    ' alert threshold.',
                    false,
                    route('fuel')
                );
            }

            $fuelLogResult = $this->fuelEfficiencyService->enrich($fuelLogResult);

            return response()->json([
                'success' => true,
                'message' => 'Fuel record updated successfully.',
                'fuelLog' => $fuelLogResult,
            ]);

        } catch (\Exception $e) {
            $error = ClientSafeError::from($e, 422);

            return response()->json([
                'success' => false,
                'message' => $error->message,
            ], $error->status);
        }
    }

    /**
     * Remove the specified fuel record.
     */
    public function destroy(FuelLog $fuelLog)
    {
        $this->authorize('delete', $fuelLog);

        /*
        |--------------------------------------------------------------------------
        | Important:
        | We should NOT simply delete a fuel record after it has
        | changed the vehicle's current_fuel/current_odometer.
        |
        | For now this endpoint is intentionally restricted.
        |--------------------------------------------------------------------------
        */
        return response()->json([
            'success' => false,
            'message' => 'Fuel records cannot be deleted because they affect vehicle fuel and mileage history.',
        ], 422);
    }

    /**
     * Bulk delete fuel records.
     *
     * Fuel records are intentionally protected because they affect
     * vehicle fuel and mileage history.
     */
    public function bulkDelete(Request $request)
    {
        $this->authorize('deleteAny', FuelLog::class);

        $validator = Validator::make(
            $request->all(),
            [
                'ids' => [
                    'required',
                    'array',
                    'min:1',
                ],
                'ids.*' => [
                    'integer',
                    'exists:fuel_logs,id',
                ],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please select valid fuel records.',
                'errors' => $validator->errors(),
            ], 422);
        }

        return response()->json([
            'success' => false,
            'message' => 'Fuel records cannot be deleted because they affect vehicle fuel and mileage history.',
        ], 422);
    }

    private function isActiveFuelStation(
        ?string $stationName,
        array $fuelStations
    ): bool {
        $stationName = trim(
            (string) $stationName
        );

        if ($stationName === '') {
            return false;
        }

        foreach ($fuelStations as $station) {
            if (
                ($station['contractType'] ?? 'Contractual') ===
                    'Contractual' &&
                ($station['active'] ?? true) === true &&
                strcasecmp(
                    trim((string) ($station['name'] ?? '')),
                    $stationName
                ) === 0
            ) {
                return true;
            }
        }

        return false;
    }

    private function generateFuelNumber(): string
    {
        $year = now()->format('Y');
        $month = now()->format('m');

        $prefix = "FUEL-{$year}-{$month}";

        $lastFuel = FuelLog::where(
            'fuel_number',
            'like',
            $prefix.'%'
        )
            ->orderByDesc('fuel_number')
            ->first();

        $nextSequence = 1;

        if ($lastFuel) {
            $lastNumber = (int) substr(
                $lastFuel->fuel_number,
                strlen($prefix)
            );

            $nextSequence = $lastNumber + 1;
        }

        return $prefix.str_pad(
            $nextSequence,
            3,
            '0',
            STR_PAD_LEFT
        );
    }

    public function nextNumber()
    {
        $this->authorize('create', FuelLog::class);

        return response()->json([
            'fuel_number' => $this->generateFuelNumber(),
        ]);
    }

    private function getFuelAuditValues(
        FuelLog $fuelLog
    ): array {
        return [
            'fuel_number' => $fuelLog->fuel_number,

            'vehicle_id' => $fuelLog->vehicle_id,

            'driver_id' => $fuelLog->driver_id,

            'fuel_amount' => $fuelLog->fuel_amount,

            'fill_type' => $fuelLog->fill_type,

            'cost_per_liter' => $fuelLog->cost_per_liter,

            'cost' => $fuelLog->cost,

            'odometer' => $fuelLog->odometer,

            'date' => $fuelLog->date
                    ? Carbon::parse(
                        $fuelLog->date
                    )->format('Y-m-d')
                    : null,

            'refuel_time' => $fuelLog->refuel_time,

            'fuel_type' => $fuelLog->fuel_type,

            'fuel_station' => $fuelLog->fuel_station,

            'payment_method' => $fuelLog->payment_method,
        ];
    }
}

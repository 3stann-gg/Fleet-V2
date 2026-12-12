<?php

namespace App\Http\Controllers;

use App\Models\FleetSetting;
use App\Models\Vehicle;
use App\Services\AuditLogService;
use App\Services\MaintenanceCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SettingsController extends Controller
{
    private const GENERAL_RULES = [
        'organizationName' => ['sometimes', 'required', 'string', 'max:120'],
        'fleetUnitName' => ['sometimes', 'nullable', 'string', 'max:80'],
        'contactEmail' => ['sometimes', 'nullable', 'email', 'max:120'],
        'contactPhone' => ['sometimes', 'nullable', 'string', 'max:40'],
        'defaultLandingPage' => ['sometimes', 'required', 'in:dashboard,vehicles,reservations,dispatch,reports'],
        'defaultRowsPerPage' => ['sometimes', 'required', 'integer', 'in:5,10,20,25,50'],
    ];

    public function index(): View
    {
        Gate::authorize('settings.view');

        return view('settings.index', ['generalSettingKeys' => array_keys(self::GENERAL_RULES)]);
    }

    public function show(): JsonResponse
    {
        $record = FleetSetting::query()
            ->latest('id')
            ->first();

        return response()->json([
            'settings' => $record?->settings,
            'updated_at' => $record?->updated_at,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        if (Gate::allows('settings.general.update')) {
            return $this->updateGeneral($request);
        }

        Gate::authorize('settings.update');

        $request->validate([
            'settings' => [
                'required',
                'array',
            ],
            'settings.vehicles' => ['sometimes', 'array'],
            'settings.vehicles.defaultStatus' => [
                'sometimes',
                Rule::in(Vehicle::MANUAL_STATUSES),
            ],
        ]);

        $record = FleetSetting::query()
            ->latest('id')
            ->first();

        $oldSettings =
            $record?->settings ?? [];

        $newSettings =
            $request->input('settings');

        $record = DB::transaction(
            function () use (
                $record,
                $newSettings,
                $request,
                $oldSettings
            ) {
                if (! $record) {
                    $record =
                        new FleetSetting;
                }

                $record->settings =
                    $newSettings;

                $record->updated_by =
                    $request->user()?->id;

                $record->save();

                if ($oldSettings !== $newSettings) {
                    AuditLogService::log(
                        module: 'Settings',
                        action: 'Updated',
                        description: 'Updated fleet system settings.',
                        record: $record,
                        oldValues: [
                            'settings' => $oldSettings,
                        ],
                        newValues: [
                            'settings' => $newSettings,
                        ]
                    );
                }

                return $record;
            }
        );

        return response()->json([
            'message' => 'Fleet settings saved successfully.',

            'settings' => $record->settings,

            'updated_at' => $record->updated_at,
        ]);
    }

    private function updateGeneral(Request $request): JsonResponse
    {
        Gate::authorize('settings.general.update');

        $input = $request->all();
        $settings = $input['settings'] ?? null;
        $general = is_array($settings) ? ($settings['general'] ?? null) : null;
        abort_if(
            array_diff(array_keys($input), ['settings', '_token', '_method']) !== []
                || (is_array($settings) && array_diff(array_keys($settings), ['general']) !== [])
                || (is_array($general) && array_diff(array_keys($general), array_keys(self::GENERAL_RULES)) !== []),
            403,
            'Only the approved General Fleet settings can be updated.'
        );

        $rules = ['settings.general' => ['required', 'array', 'min:1']];
        foreach (self::GENERAL_RULES as $field => $fieldRules) {
            $rules['settings.general.'.$field] = $fieldRules;
        }
        $patch = $request->validate($rules)['settings']['general'];
        if (array_key_exists('defaultRowsPerPage', $patch)) {
            $patch['defaultRowsPerPage'] = (int) $patch['defaultRowsPerPage'];
        }

        $record = DB::transaction(function () use ($patch, $request): FleetSetting {
            $record = FleetSetting::query()->latest('id')->lockForUpdate()->first() ?? new FleetSetting;
            $settings = $record->settings ?? [];
            $general = $settings['general'] ?? [];
            abort_unless(is_array($general), 422, 'The stored General Fleet settings are invalid.');

            $changes = array_filter($patch, fn ($value, string $key): bool => ! array_key_exists($key, $general) || $general[$key] !== $value, ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return $record;
            }

            $settings['general'] = array_replace($general, $changes);
            $record->settings = $settings;
            $record->updated_by = $request->user()->id;
            $record->save();

            AuditLogService::log(
                module: 'Settings', action: 'Updated', description: 'Updated General Fleet settings.', record: $record,
                oldValues: ['settings' => ['general' => array_intersect_key($general, $changes)]],
                newValues: ['settings' => ['general' => $changes]],
            );

            return $record;
        }, 3);

        return response()->json([
            'message' => 'Fleet settings saved successfully.',
            'settings' => $record->settings,
            'updated_at' => $record->updated_at,
        ]);
    }

    public function updateFuelStation(Request $request): JsonResponse
    {
        Gate::authorize('settings.fuel_stations.update');

        abort_if(array_diff(array_keys($request->all()), ['settings', '_token', '_method']) !== [], 403);
        $input = $request->validate([
            'settings' => ['required', 'array:fuel'],
            'settings.fuel' => ['required', 'array:fuelStations'],
            'settings.fuel.fuelStations' => ['required', 'array', 'list', 'size:1'],
            'settings.fuel.fuelStations.0' => ['required', 'array:id,name,active'],
            'settings.fuel.fuelStations.0.id' => ['required', 'string', 'max:160'],
            'settings.fuel.fuelStations.0.name' => ['required', 'string', 'max:120'],
            'settings.fuel.fuelStations.0.active' => ['required', 'boolean'],
        ])['settings']['fuel']['fuelStations'][0];
        $station = ['id' => $input['id'], 'name' => $input['name'], 'contractType' => 'Contractual', 'active' => (bool) $input['active']];

        $record = DB::transaction(function () use ($request, $station): FleetSetting {
            $record = FleetSetting::query()->latest('id')->lockForUpdate()->first() ?? new FleetSetting;
            $settings = $record->settings ?? [];
            $fuel = $settings['fuel'] ?? [];
            abort_unless(is_array($fuel), 422, 'The stored Fuel settings are invalid.');
            $stations = $fuel['fuelStations'] ?? [];
            abort_unless(is_array($stations) && array_is_list($stations), 422, 'The stored fuel stations are invalid.');

            $index = count($stations);
            foreach ($stations as $key => $existing) {
                if (trim((string) ($existing['id'] ?? '')) === $station['id']) {
                    $index = $key;
                } elseif (Str::lower(trim((string) ($existing['name'] ?? ''))) === Str::lower($station['name'])) {
                    throw ValidationException::withMessages([
                        'settings.fuel.fuelStations.0.name' => 'That fuel station already exists.',
                    ]);
                }
            }
            $oldStation = $stations[$index] ?? [];
            $newStation = array_replace($oldStation, $station);
            if ($newStation === $oldStation) {
                return $record;
            }

            $stations[$index] = $newStation;
            $settings['fuel'] = array_replace($fuel, ['fuelStations' => $stations]);
            $record->settings = $settings;
            $record->updated_by = $request->user()->id;
            $record->save();

            AuditLogService::log(
                module: 'Settings', action: 'Updated', description: 'Updated a contractual fuel station.', record: $record,
                oldValues: ['fuelStation' => $oldStation], newValues: ['fuelStation' => $newStation],
            );

            return $record;
        }, 3);

        return response()->json([
            'message' => 'Fuel station saved successfully.',
            'settings' => ['fuel' => ['fuelStations' => $record->settings['fuel']['fuelStations']]],
            'updated_at' => $record->updated_at,
        ]);
    }

    /**
     * Save one maintenance service type or one technician/workshop. Accepts no
     * other setting, never removes an entry, and leaves the rest of the
     * settings document untouched.
     */
    public function updateMaintenanceCatalog(Request $request, MaintenanceCatalogService $catalog): JsonResponse
    {
        Gate::authorize('settings.maintenance_catalog.update');

        abort_if(array_diff(array_keys($request->all()), ['settings', '_token', '_method']) !== [], 403);
        $noControlCharacters = 'not_regex:/[\x00-\x1F\x7F]/';
        $request->validate([
            'settings' => ['required', 'array:maintenance'],
            'settings.maintenance' => ['required', 'array:serviceTypes,providers', 'size:1'],
            'settings.maintenance.serviceTypes' => ['sometimes', 'array', 'list', 'size:1'],
            'settings.maintenance.serviceTypes.0' => ['required_with:settings.maintenance.serviceTypes', 'array:id,name,defaultCost,active'],
            'settings.maintenance.serviceTypes.0.id' => ['required_with:settings.maintenance.serviceTypes', 'string', 'max:160', 'regex:/^[A-Za-z0-9_-]+$/'],
            'settings.maintenance.serviceTypes.0.name' => ['required_with:settings.maintenance.serviceTypes', 'string', 'max:100', $noControlCharacters],
            'settings.maintenance.serviceTypes.0.defaultCost' => ['required_with:settings.maintenance.serviceTypes', 'numeric', 'min:0', 'max:1000000'],
            'settings.maintenance.serviceTypes.0.active' => ['required_with:settings.maintenance.serviceTypes', 'boolean'],
            'settings.maintenance.providers' => ['sometimes', 'array', 'list', 'size:1'],
            'settings.maintenance.providers.0' => ['required_with:settings.maintenance.providers', 'array:id,name,type,contractType,active'],
            'settings.maintenance.providers.0.id' => ['required_with:settings.maintenance.providers', 'string', 'max:160', 'regex:/^[A-Za-z0-9_-]+$/'],
            'settings.maintenance.providers.0.name' => ['required_with:settings.maintenance.providers', 'string', 'max:120', $noControlCharacters],
            'settings.maintenance.providers.0.type' => ['required_with:settings.maintenance.providers', Rule::in(['Technician', 'Workshop'])],
            'settings.maintenance.providers.0.contractType' => ['required_with:settings.maintenance.providers', Rule::in(['Contractual', 'In-house'])],
            'settings.maintenance.providers.0.active' => ['required_with:settings.maintenance.providers', 'boolean'],
        ]);

        $list = $request->has('settings.maintenance.serviceTypes') ? 'serviceTypes' : 'providers';
        $saved = $catalog->save($list, $request->input("settings.maintenance.{$list}.0"), $request->user()->id);

        return response()->json([
            'message' => $list === 'serviceTypes' ? 'Service type saved successfully.' : 'Technician / workshop saved successfully.',
            'settings' => ['maintenance' => $saved['catalog']],
            'updated_at' => $saved['record']->updated_at,
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        Gate::authorize('settings.update');

        $record = FleetSetting::query()
            ->latest('id')
            ->first();

        if ($record) {
            DB::transaction(
                function () use ($record) {
                    $oldSettings =
                        $record->settings ?? [];

                    AuditLogService::log(
                        module: 'Settings',
                        action: 'Reset',
                        description: 'Reset fleet system settings to defaults.',
                        record: $record,
                        oldValues: [
                            'settings' => $oldSettings,
                        ],
                        newValues: [
                            'settings' => [],
                        ]
                    );

                    $record->delete();
                }
            );
        }

        return response()->json([
            'message' => 'Fleet settings reset successfully.',
        ]);
    }
}

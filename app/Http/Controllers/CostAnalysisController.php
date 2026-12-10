<?php

namespace App\Http\Controllers;

use App\Models\Dispatch;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\Vehicle;
use App\Services\EnergyAnalyticsService;
use App\Services\FinanceBudgetService;
use App\Services\FuelBudgetImpactService;
use App\Services\FuelCostProjectionService;
use App\Services\FuelPriceAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CostAnalysisController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request, FinanceBudgetService $financeBudget): View
    {
        $user = $request->user();

        abort_unless(
            $user?->hasPermission('cost_analysis.view'),
            403
        );

        $costAnalysisPermissions = [
            'role' => $user->role,

            'canView' => $user->hasPermission('cost_analysis.view'),

            'canManageBudget' => $user->canModuleAction(
                'cost_analysis',
                'manage'
            ),
        ];

        return view(
            'cost-analysis.index',
            [
                'costAnalysisPermissions' => $costAnalysisPermissions,
                'financeBudgetOverview' => $financeBudget->overview(
                    $user,
                    $request->query->has('finance_fiscal_year') ? ($request->query('finance_fiscal_year') ?? '') : null,
                ),
            ]
        );
    }

    /**
     * Cost Analysis consolidated data endpoint.
     */
    public function data(Request $request)
    {
        /*
        |--------------------------------------------------------------------------
        | Cost Analysis Access
        |--------------------------------------------------------------------------
        |
        | This endpoint belongs to Cost Analysis itself.
        | We do not require the user to independently have access
        | to Fuel, Maintenance, Dispatch, or Vehicles.
        |
        */
        abort_unless(
            $request->user()?->hasPermission('cost_analysis.view'),
            403
        );

        /*
        |--------------------------------------------------------------------------
        | Vehicles
        |--------------------------------------------------------------------------
        */
        $vehicles = Vehicle::query()
            ->select([
                'id',
                'brand',
                'model',
                'vehicle_type',
                'department',
                'plate_number',
                'powertrain_type',
            ])
            ->orderBy('id')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Fuel Transactions
        |--------------------------------------------------------------------------
        */
        $fuel = FuelLog::query()
            ->with([
                'vehicle:id,brand,model,vehicle_type,department,plate_number',
                'driver:id,first_name,last_name',
            ])
            ->select([
                'id',
                'fuel_number',
                'vehicle_id',
                'driver_id',
                'fuel_amount',
                'cost_per_liter',
                'cost',
                'date',
                'fuel_type',
                'fuel_station',
            ])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Maintenance Transactions
        |--------------------------------------------------------------------------
        |
        | Only completed maintenance records are considered actual expenses.
        |
        */
        $maintenance = Maintenance::query()
            ->with([
                'vehicle:id,brand,model,vehicle_type,department,plate_number',
            ])
            ->select([
                'id',
                'maintenance_number',
                'vehicle_id',
                'maintenance_type',
                'description',
                'maintenance_date',
                'completion_date',
                'cost',
                'status',
            ])
            ->where('status', 'Completed')
            ->orderByDesc('completion_date')
            ->orderByDesc('id')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Dispatch / Trip Operational Information
        |--------------------------------------------------------------------------
        |
        | Dispatch currently has no authoritative monetary trip cost,
        | therefore Cost Analysis must not invent one.
        |
        | Department is obtained from RoutePlan / Reservation context,
        | not from Vehicle.
        |
        */
        $dispatches = Dispatch::query()
            ->with([
                'reservation.vehicle:id,brand,model,vehicle_type,department,plate_number',

                'reservation.driver:id,first_name,last_name',

                'reservation.routePlan:id,reservation_id,origin,destination,department,estimated_distance',
            ])
            ->select([
                'id',
                'dispatch_number',
                'reservation_id',
                'dispatch_date',
                'trip_status',
            ])
            ->orderByDesc('dispatch_date')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'vehicles' => $vehicles,
            'fuel' => $fuel,
            'maintenance' => $maintenance,
            'dispatches' => $dispatches,
        ]);
    }

    public function energyAnalytics(Request $request, EnergyAnalyticsService $analytics): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('cost_analysis.view'), 403);

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'vehicle_id' => ['nullable', 'integer', Rule::exists((new Vehicle)->getTable(), 'id')],
            'vehicle_type' => ['nullable', Rule::in(Vehicle::TYPE_OPTIONS)],
            'powertrain_type' => ['nullable', Rule::in(array_keys(Vehicle::POWERTRAIN_LABELS))],
            'department' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json($analytics->analyze($validated));
    }

    /**
     * Recorded fuel price history by fuel type. Read-only and restricted to Cost Analysis viewers.
     */
    public function fuelPrices(Request $request, FuelPriceAnalyticsService $prices): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('cost_analysis.view'), 403);

        $validated = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            ...$this->fuelFilterRules(),
            'fuel_type' => ['nullable', Rule::in(array_keys(FuelLog::FUEL_FAMILIES))],
        ]);

        return response()->json($prices->analyze($validated));
    }

    /**
     * Scenario fuel cost projection with an optional read-only Finance budget comparison. Nothing
     * is stored and no Finance expense, commitment or budget change is created.
     */
    public function fuelProjection(Request $request, FuelCostProjectionService $projection, FuelBudgetImpactService $budgetImpact): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('cost_analysis.view'), 403);

        $validated = $request->validate([
            'fuel_type' => ['required', Rule::in(array_keys(FuelLog::FUEL_FAMILIES))],
            'baseline_source' => ['required', Rule::in(['latest_recorded', 'volume_weighted', 'manual'])],
            'baseline_price' => ['nullable', 'required_if:baseline_source,manual', 'prohibited_unless:baseline_source,manual', 'numeric', 'min:0.01', 'max:99999.99', 'decimal:0,2'],
            'consumption_source' => ['required', Rule::in(['historical', 'manual'])],
            'monthly_liters' => ['nullable', 'required_if:consumption_source,manual', 'prohibited_unless:consumption_source,manual', 'numeric', 'min:0.01', 'max:9999999.99', 'decimal:0,2'],
            'lookback_months' => ['nullable', 'integer', Rule::in(config('fleet_fuel_analytics.history_lookback_months'))],
            'increase_type' => ['required', Rule::in(['per_liter', 'percent'])],
            'increase_value' => ['required', 'numeric', 'decimal:0,2', $request->input('increase_type') === 'percent' ? 'between:-99.99,1000' : 'between:-9999.99,9999.99'],
            'months' => ['required', 'integer', Rule::in(config('fleet_fuel_analytics.projection_periods_months'))],
            'include_budget' => ['nullable', 'boolean'],
            ...$this->fuelFilterRules(),
        ]);

        $result = $projection->project($validated, CarbonImmutable::now((string) config('app.timezone'))->startOfDay());
        $result['budget_impact'] = $budgetImpact->compare($request->user(), $result['selected'], $request->boolean('include_budget'));

        return response()->json($result);
    }

    /** @return array<string, array<int, mixed>> */
    private function fuelFilterRules(): array
    {
        return [
            'vehicle_id' => ['nullable', 'integer', Rule::exists((new Vehicle)->getTable(), 'id')],
            'vehicle_type' => ['nullable', Rule::in(Vehicle::TYPE_OPTIONS)],
            'powertrain_type' => ['nullable', Rule::in(array_keys(Vehicle::POWERTRAIN_LABELS))],
        ];
    }
}

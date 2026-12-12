<?php

namespace App\Http\Controllers;

use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use App\Services\VehicleMaintenancePlanningService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * JSON endpoints for acquisition-aware preventive maintenance planning.
 */
class VehicleMaintenancePlanController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private VehicleMaintenancePlanningService $planning,
    ) {}

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', VehicleMaintenancePlan::class);

        $vehicles = Vehicle::query()
            ->whereNull('archived_at')
            ->orderBy('brand')
            ->orderBy('model')
            ->orderBy('id')
            ->get()
            ->map(fn (Vehicle $vehicle): array => [
                'id' => $vehicle->id,
                'name' => trim("{$vehicle->brand} {$vehicle->model}"),
                'plate_number' => $vehicle->plate_number,
                'planning' => $this->planning->summarize($vehicle),
            ]);

        return response()->json([
            'success' => true,
            'vehicles' => $vehicles,
            'options' => [
                'plan_types' => VehicleMaintenancePlan::TYPE_LABELS,
                'time_units' => VehicleMaintenancePlan::TIME_UNITS,
                'basis_sources' => VehicleMaintenancePlan::BASIS_SOURCES,
                'history_statuses' => Vehicle::MAINTENANCE_HISTORY_STATUSES,
            ],
        ]);
    }

    public function show(Vehicle $vehicle): JsonResponse
    {
        $this->authorize('viewAny', VehicleMaintenancePlan::class);

        return response()->json(['success' => true, 'planning' => $this->planning->summarize($vehicle)]);
    }

    public function store(Request $request, Vehicle $vehicle): JsonResponse
    {
        $this->authorize('manage', VehicleMaintenancePlan::class);

        return $this->respond(function () use ($request, $vehicle): array {
            $this->planning->createPlan($vehicle, $request->all(), $request->user());

            return ['message' => 'Maintenance plan configured.', 'vehicle' => $vehicle->refresh(), 'status' => 201];
        });
    }

    public function update(Request $request, VehicleMaintenancePlan $plan): JsonResponse
    {
        $this->authorize('update', $plan);

        return $this->respond(function () use ($request, $plan): array {
            $this->planning->updatePlan($plan, $request->all(), $request->user());

            return ['message' => 'Maintenance plan updated.', 'vehicle' => $plan->vehicle()->firstOrFail()];
        });
    }

    public function retire(Request $request, VehicleMaintenancePlan $plan): JsonResponse
    {
        $this->authorize('update', $plan);

        return $this->respond(function () use ($request, $plan): array {
            $this->planning->retirePlan($plan, (string) $request->input('change_reason', ''), $request->user());

            return ['message' => 'Maintenance plan retired.', 'vehicle' => $plan->vehicle()->firstOrFail()];
        });
    }

    public function intake(Request $request, Vehicle $vehicle): JsonResponse
    {
        $this->authorize('manage', VehicleMaintenancePlan::class);

        return $this->respond(function () use ($request, $vehicle): array {
            $vehicle = $this->planning->recordIntake($vehicle, $request->all(), $request->user());

            return ['message' => 'Acquisition and intake details recorded.', 'vehicle' => $vehicle];
        });
    }

    /**
     * @param  callable(): array{message: string, vehicle: Vehicle, status?: int}  $action
     */
    private function respond(callable $action): JsonResponse
    {
        try {
            $result = $action();
        } catch (ValidationException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Please check the maintenance planning information.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'planning' => $this->planning->summarize($result['vehicle']->refresh()),
        ], $result['status'] ?? 200);
    }
}

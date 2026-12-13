<?php

namespace App\Http\Controllers;

use App\Models\Vehicle;
use App\Models\VehicleOdometerCorrection;
use App\Services\VehicleOdometerCorrectionService;
use App\Services\VehicleOdometerService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * JSON endpoints for four-eyes odometer corrections (risk R-13).
 */
class VehicleOdometerCorrectionController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private VehicleOdometerCorrectionService $corrections,
        private VehicleOdometerService $odometer,
    ) {}

    public function store(Request $request, Vehicle $vehicle): JsonResponse
    {
        $this->authorize('vehicles.update');

        return $this->respond($request, $vehicle, function () use ($request, $vehicle): array {
            $this->corrections->request($vehicle, $request->only(['corrected_reading_km', 'reason', 'evidence_reference']), $request->user());

            return ['message' => 'Odometer correction submitted for approval.', 'status' => 201];
        });
    }

    public function approve(Request $request, VehicleOdometerCorrection $correction): JsonResponse
    {
        $this->authorize(VehicleOdometerCorrectionService::APPROVE_PERMISSION);

        return $this->respond($request, $correction->vehicle()->firstOrFail(), function () use ($request, $correction): array {
            $this->corrections->approve($correction, $request->user(), $request->input('review_note'));

            return ['message' => 'Odometer correction approved and applied.'];
        });
    }

    public function reject(Request $request, VehicleOdometerCorrection $correction): JsonResponse
    {
        $this->authorize(VehicleOdometerCorrectionService::APPROVE_PERMISSION);

        return $this->respond($request, $correction->vehicle()->firstOrFail(), function () use ($request, $correction): array {
            $this->corrections->reject($correction, $request->user(), $request->input('review_note'));

            return ['message' => 'Odometer correction rejected.'];
        });
    }

    /**
     * @param  callable(): array{message: string, status?: int}  $action
     */
    private function respond(Request $request, Vehicle $vehicle, callable $action): JsonResponse
    {
        try {
            $result = $action();
        } catch (ValidationException $exception) {
            return response()->json([
                'success' => false,
                'message' => collect($exception->errors())->flatten()->first() ?? 'Please check the odometer correction.',
                'errors' => $exception->errors(),
            ], 422);
        } catch (AuthorizationException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 403);
        }

        $vehicle->refresh();

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'odometer_state' => $this->odometer->state($vehicle),
            'odometer_correction' => $this->corrections->present($vehicle, $request->user()),
        ], $result['status'] ?? 200);
    }
}

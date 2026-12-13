<?php

namespace App\Http\Controllers;

use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\TripLog;
use App\Models\Vehicle;
use App\Services\AuditLogService;
use App\Services\PrivateTripProofStorage;
use App\Services\UploadedPhotoStorage;
use App\Services\VehicleOdometerService;
use App\Support\Log1ReservationIdentity;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TripLogController extends Controller
{
    use AuthorizesRequests;

    private const PROOF_FIELDS = [
        'logbook' => 'logbook_photo',
        'arrival' => 'arrival_proof_photo',
        'delivery' => 'delivery_proof_photo',
    ];

    private const PRIVATE_PROOF_PREFIX = 'log1-trip-logs/';

    private const SUPPLIER_PROOF_PREFIX = 'log2-trip-logs/';

    private function isPrivateProof(mixed $path): bool
    {
        return PrivateTripProofStorage::isPrivate($path);
    }

    /**
     * Display trip logs.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = TripLog::with([
            'dispatch.reservation.vehicle',
            'dispatch.reservation.driver',
            'submittedBy',
        ])
            ->latest();

        /*
        |--------------------------------------------------------------------------
        | Driver scope
        |--------------------------------------------------------------------------
        */
        if ($user->hasRole('driver')) {
            $driverId = $user->driverProfile?->id;

            if ($driverId) {
                $query->whereHas(
                    'dispatch.reservation',
                    function ($reservation) use ($driverId) {
                        $reservation->where(
                            'driver_id',
                            $driverId
                        );
                    }
                );
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($user->hasRole('department_head')) {
            $department = $user->department;

            $department
                ? $query->whereHas(
                    'dispatch.reservation',
                    fn ($reservation) => $reservation->where('department', $department)
                )
                : $query->whereRaw('1 = 0');
        }

        return response()->json([
            'success' => true,
            'trip_logs' => $query->get(),
        ]);
    }

    /**
     * Display a specific trip log.
     */
    public function show(TripLog $tripLog): JsonResponse
    {
        $tripLog->load([
            'dispatch.reservation.vehicle',
            'dispatch.reservation.driver',
            'dispatch.reservation.routePlan',
            'submittedBy',
        ]);

        abort_unless($tripLog->dispatch, 403);
        $this->authorize('view', $tripLog->dispatch);

        $proofUrls = [];
        foreach (self::PROOF_FIELDS as $kind => $field) {
            if ($this->isPrivateProof($tripLog->{$field}) || UploadedPhotoStorage::isStoredPhoto($tripLog->{$field})) {
                $proofUrls[$field] = route('trip-logs.proof', [$tripLog, $kind]);
            }
        }
        $tripLog->setAttribute('proof_urls', $proofUrls);

        return response()->json([
            'success' => true,
            'trip_log' => $tripLog,
        ]);
    }

    public function proof(TripLog $tripLog, string $kind): StreamedResponse
    {
        abort_unless($tripLog->dispatch, 404);
        $this->authorize('view', $tripLog->dispatch);
        $field = self::PROOF_FIELDS[$kind] ?? null;
        $path = $field === null ? null : $tripLog->{$field};
        if (! $this->isPrivateProof($path)) {
            return app(UploadedPhotoStorage::class)->response($path);
        }
        if (str_starts_with($path, 'db:')) {
            return app(PrivateTripProofStorage::class)->response($path);
        }
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Create a Trip Log for a completed dispatch.
     */
    public function store(
        Request $request,
        Dispatch $dispatch
    ): JsonResponse {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Only authenticated drivers can submit Trip Logs.
        |--------------------------------------------------------------------------
        */
        if (! $user->hasRole('driver')) {
            abort(403);
        }

        $driverId = $user->driverProfile?->id;

        if (! $driverId) {
            abort(403);
        }

        /*
        |--------------------------------------------------------------------------
        | Load dispatch relationships.
        |--------------------------------------------------------------------------
        */
        $dispatch->load([
            'reservation.vehicle',
            'reservation.driver',
        ]);

        $reservation = $dispatch->reservation;

        if (! $reservation) {
            throw ValidationException::withMessages([
                'dispatch' => 'This dispatch has no associated reservation.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Verify current driver owns the dispatch.
        |--------------------------------------------------------------------------
        */
        if ((int) $reservation->driver_id !== (int) $driverId) {
            abort(403);
        }

        /*
        |--------------------------------------------------------------------------
        | Only Completed dispatches can receive a Trip Log.
        |--------------------------------------------------------------------------
        */
        if (
            strtolower(
                trim((string) $dispatch->trip_status)
            ) !== 'completed'
        ) {
            throw ValidationException::withMessages([
                'dispatch' => 'A Trip Log can only be submitted for a completed dispatch.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent duplicate Trip Logs.
        |--------------------------------------------------------------------------
        */
        if ($dispatch->tripLog()->exists()) {
            throw ValidationException::withMessages([
                'dispatch' => 'A Trip Log has already been submitted for this dispatch.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Trip Log data and photos.
        |--------------------------------------------------------------------------
        */
        $validated = $request->validate([
            'start_odometer' => VehicleOdometerService::rules(true),

            'end_odometer' => VehicleOdometerService::rules(true),

            'distance' => [
                'required',
                'numeric',
                'min:0',
                'max:'.VehicleOdometerService::MAX_READING_KM,
                'decimal:0,2',
            ],

            'fuel_used' => [
                'required',
                'numeric',
                'min:0',
            ],

            'logbook_photo' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],

            'arrival_proof_photo' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],

            'delivery_proof_photo' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:5000',
            ],
        ]);

        /*
        |--------------------------------------------------------------------------
        | Delivery Proof Requirement
        |--------------------------------------------------------------------------
        | Proof of delivery is only required for Supply Delivery dispatches.
        |--------------------------------------------------------------------------
        */
        if ($reservation->requiresTransportProof() && ! $request->hasFile('delivery_proof_photo')) {
            throw ValidationException::withMessages([
                'delivery_proof_photo' => $reservation->isSupplierPickup() ? 'Pickup proof is required.' : 'Proof of delivery is required for Supply Delivery dispatches.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Odometer validation
        |--------------------------------------------------------------------------
        */
        if (
            (float) $validated['end_odometer'] <
            (float) $validated['start_odometer']
        ) {
            throw ValidationException::withMessages([
                'end_odometer' => 'End odometer cannot be lower than start odometer.',
            ]);
        }

        /*
        | Distance travelled is ending odometer minus starting odometer. A submitted distance
        | that disagrees by more than 0.1 km is rejected rather than silently trusted.
        */
        $odometerDistance = round((float) $validated['end_odometer'] - (float) $validated['start_odometer'], 2);

        if (abs($odometerDistance - (float) $validated['distance']) > 0.1) {
            throw ValidationException::withMessages([
                'distance' => 'Distance must equal the end odometer minus the start odometer ('.number_format($odometerDistance, 2).' km).',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Store proof images.
        |--------------------------------------------------------------------------
        */
        $storedFiles = [];
        $disk = null;

        try {
            $tripLog = DB::transaction(
                function () use (
                    $dispatch,
                    $request,
                    $user,
                    $driverId,
                    $validated,
                    &$storedFiles,
                    &$disk,
                ): TripLog {
                    $lockedDispatch = Dispatch::lockForUpdate()->findOrFail($dispatch->id);
                    $currentReservation = Reservation::lockForUpdate()->findOrFail($lockedDispatch->reservation_id);
                    abort_unless((int) $currentReservation->driver_id === (int) $driverId, 403);
                    $supplierPickup = $currentReservation->isSupplierPickup();
                    $privateProof = $supplierPickup || Log1ReservationIdentity::requiresInternalRouting($currentReservation);
                    if ($lockedDispatch->trip_status !== 'Completed' || $lockedDispatch->tripLog()->exists()
                        || ($privateProof && $lockedDispatch->archived_at)) {
                        throw ValidationException::withMessages(['dispatch' => 'This dispatch is no longer eligible for a new trip log.']);
                    }
                    if ($currentReservation->requiresTransportProof() && ! $request->hasFile('delivery_proof_photo')) {
                        throw ValidationException::withMessages(['delivery_proof_photo' => $supplierPickup ? 'Pickup proof is required.' : 'Proof of delivery is required for Supply Delivery dispatches.']);
                    }

                    $disk = $privateProof ? config('filesystems.private_trip_proofs') : null;
                    if ($privateProof && ! in_array($disk, ['database', 'local'], true)) {
                        abort(503, 'Private proof storage is unavailable.');
                    }
                    $directory = $supplierPickup ? self::SUPPLIER_PROOF_PREFIX : ($privateProof ? self::PRIVATE_PROOF_PREFIX : 'trip-logs/');
                    foreach (self::PROOF_FIELDS as $kind => $field) {
                        $file = $request->file($field);
                        if ($file === null) {
                            continue;
                        }
                        if ($disk === null) {
                            $path = app(UploadedPhotoStorage::class)->store($file, $directory.$kind);
                        } elseif ($disk === 'database') {
                            if ($file->getSize() > PrivateTripProofStorage::MAX_KIB * 1024) {
                                throw ValidationException::withMessages([$field => 'Use an image no larger than 1 MiB.']);
                            }
                            $path = app(PrivateTripProofStorage::class)->store($file->hashName($directory.$kind), $file->get());
                        } else {
                            $path = $file->store($directory.$kind, $disk);
                        }
                        if ($path === false) {
                            throw new \RuntimeException('A trip proof image could not be stored.');
                        }
                        $storedFiles[$field] = $path;
                    }

                    $tripLog = TripLog::create([
                        'dispatch_id' => $lockedDispatch->id,
                        ...Arr::only($validated, ['start_odometer', 'end_odometer', 'distance', 'fuel_used', 'notes']),
                        ...$storedFiles,
                        'submitted_at' => now(),
                        'submitted_by' => $user->id,
                    ]);
                    /*
                    | The completed trip's end odometer feeds the vehicle's current reading through the
                    | shared forward-only rule; an earlier, lower reading stays a historical record.
                    */
                    $tripVehicle = Vehicle::query()->lockForUpdate()->find($currentReservation->vehicle_id);

                    if ($tripVehicle) {
                        app(VehicleOdometerService::class)->record(
                            $tripVehicle,
                            $validated['end_odometer'],
                            $lockedDispatch->completed_at ?? now(),
                            'trip_log',
                            'end_odometer',
                        );
                    }

                    if ($privateProof) {
                        AuditLogService::log('Dispatch Management', 'Submitted Trip Log',
                            "Submitted trip log and transport proof for dispatch {$lockedDispatch->dispatch_number}.", $tripLog);
                    }

                    return $tripLog;
                }
            );

        } catch (\Throwable $e) {
            /*
            |--------------------------------------------------------------------------
            | Clean up uploaded files if database save fails.
            |--------------------------------------------------------------------------
            */
            if ($disk === 'database' && ! $e instanceof ValidationException) {
                Log::error('Private trip proof write failed.', ['exception_type' => $e::class]);
                abort(503, 'Private proof storage is unavailable. Try again.');
            }
            if ($storedFiles !== [] && $disk === null) {
                array_map(app(UploadedPhotoStorage::class)->delete(...), $storedFiles);
            } elseif ($storedFiles !== [] && $disk !== 'database') {
                Storage::disk($disk)->delete(array_values($storedFiles));
            }

            throw $e;
        }

        $tripLog->load(['dispatch.reservation.vehicle', 'dispatch.reservation.driver', 'submittedBy']);

        return response()->json([
            'success' => true,
            'message' => 'Trip Log submitted successfully.',
            'trip_log' => $tripLog,
        ], 201);
    }
}

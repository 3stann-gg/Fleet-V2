<?php

namespace App\Services\Clinical1;

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Reservation;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\ReservationNumberAllocator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class CreateReservation
{
    public function __construct(
        private readonly ReservationMapping $mapping,
        private readonly ReservationNumberAllocator $numbers,
    ) {}

    public function create(string $externalId, User $reviewer, array $proposal): Reservation
    {
        abort_unless(config('clinical1.enabled') === true && config('clinical1.preview_enabled') === true
            && config('clinical1.reservation_creation_enabled') === true, 404);
        abort_unless($reviewer->status === 'active' && $reviewer->canViewModule('reservations'), 403);
        Gate::forUser($reviewer)->authorize('reservations.clinical1_transport.view');
        Gate::forUser($reviewer)->authorize('create', Reservation::class);
        abort_unless($this->numbers->storageReady(), 503);

        return DB::transaction(function () use ($externalId, $reviewer, $proposal): Reservation {
            $receipt = DispatchReceipt::query()->where('external_id', $externalId)->lockForUpdate()->firstOrFail();
            abort_if($receipt->cancelled_at !== null, 409, 'This Clinic 1 receipt was cancelled.');
            abort_if($receipt->linkedReservation() !== null, 409, 'This receipt already has a Fleet reservation.');

            $assessment = $this->mapping->assess($receipt, $proposal);
            if ($assessment['blockers'] !== []) {
                throw ValidationException::withMessages($assessment['blockers']);
            }

            $attributes = $assessment['validated'];
            $capabilities = $attributes['required_capabilities'];
            unset($attributes['required_capabilities']);

            $reservation = Reservation::create([
                ...$attributes,
                'reservation_number' => $this->numbers->allocate(null),
                'requested_by' => $reviewer->id,
                'department' => $reviewer->department,
                'status' => 'Pending',
            ]);
            $reservation->requiredCapabilities()->sync($capabilities);
            DB::table('clinical1_reservation_links')->insert([
                'receipt_id' => $receipt->id,
                'reservation_id' => $reservation->id,
                'reviewed_by' => $reviewer->id,
            ]);
            AuditLogService::log(
                module: 'Reservation Management',
                action: 'Created',
                description: "Created Clinic 1 reservation {$reservation->reservation_number} for manual approval.",
                record: $reservation,
            );

            return $reservation;
        }, 3);
    }
}

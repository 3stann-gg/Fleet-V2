<?php

namespace App\Services;

use App\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ReservationNumberAllocator
{
    public function storageReady(): bool
    {
        return Schema::hasTable('reservation_number_sequences');
    }

    /** Call from within the same transaction as the reservation insert. */
    public function allocate(?string $requestedNumber = null): string
    {
        $prefix = now()->format('\\R\\E\\S-Y-m');
        DB::table('reservation_number_sequences')->upsert([['prefix' => $prefix]], ['prefix'], ['prefix']);

        if ($requestedNumber !== null) {
            if (Reservation::query()->where('reservation_number', $requestedNumber)->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['reservation_number' => 'The reservation number has already been taken.']);
            }

            return $requestedNumber;
        }

        return $this->next($prefix, lock: true);
    }

    public function preview(): string
    {
        return $this->next(now()->format('\\R\\E\\S-Y-m'));
    }

    private function next(string $prefix, bool $lock = false): string
    {
        $query = Reservation::query()->where('reservation_number', 'like', $prefix.'%');
        if ($lock) {
            $query->lockForUpdate();
        }

        $highest = 0;
        foreach ($query->pluck('reservation_number') as $number) {
            $suffix = substr($number, strlen($prefix));
            if (preg_match('/\A[0-9]{3,9}\z/', $suffix)) {
                $highest = max($highest, (int) $suffix);
            }
        }

        return $prefix.str_pad((string) ($highest + 1), 3, '0', STR_PAD_LEFT);
    }
}

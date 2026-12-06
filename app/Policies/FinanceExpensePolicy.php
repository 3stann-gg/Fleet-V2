<?php

namespace App\Policies;

use App\Models\FuelLog;
use App\Models\User;
use App\Services\FinanceExpenseReceipts;
use Illuminate\Support\Facades\Gate;

class FinanceExpensePolicy
{
    public function assigned(User $user, string $ability): bool
    {
        $assignments = config('finance_expenses.pilot_permissions');
        $abilities = is_array($assignments) ? ($assignments[$user->getKey()] ?? null) : null;

        $preparation = config('finance_expenses.preparation_enabled') === true;
        $write = config('finance_expenses.write_enabled') === true;
        $read = config('finance_expenses.status_read_enabled') === true;
        $enabled = match ($ability) {
            'prepare', 'validate' => $preparation,
            'submit', 'request_change' => $write,
            'synchronize' => $read,
            'view_status' => $preparation || $read || $write,
            default => false,
        };

        return $enabled && is_array($abilities)
            && in_array('finance_expenses.'.$ability, $abilities, true);
    }

    public function viewStatus(User $user, FuelLog $fuelLog): bool
    {
        return $this->assigned($user, 'view_status') && Gate::forUser($user)->allows('view', $fuelLog);
    }

    public function prepare(User $user, FuelLog $fuelLog): bool
    {
        return $this->viewStatus($user, $fuelLog) && $this->assigned($user, 'prepare')
            && (! app()->isProduction() || (app(FinanceExpenseReceipts::class)->storageReady()
                && app(FinanceExpenseReceipts::class)->scannerReady()));
    }

    public function validate(User $user, FuelLog $fuelLog): bool
    {
        return $this->viewStatus($user, $fuelLog) && $this->assigned($user, 'validate');
    }

    public function submit(User $user, FuelLog $fuelLog): bool
    {
        return $this->viewStatus($user, $fuelLog) && $this->assigned($user, 'submit');
    }

    public function requestChange(User $user, FuelLog $fuelLog): bool
    {
        return $this->viewStatus($user, $fuelLog) && $this->assigned($user, 'request_change');
    }
}

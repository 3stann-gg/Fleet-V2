<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VehicleMaintenancePlan;

/**
 * Viewing plans follows maintenance view access. Configuring plans, changing intervals,
 * rescheduling, retiring and recording intake assessments require maintenance update access.
 */
class VehicleMaintenancePlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('maintenance.view');
    }

    public function view(User $user, VehicleMaintenancePlan $vehicleMaintenancePlan): bool
    {
        return $user->hasPermission('maintenance.view');
    }

    public function manage(User $user): bool
    {
        return $user->hasPermission('maintenance.update');
    }

    public function update(User $user, VehicleMaintenancePlan $vehicleMaintenancePlan): bool
    {
        return $user->hasPermission('maintenance.update');
    }
}

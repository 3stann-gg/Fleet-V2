<?php

namespace App\Services\Clinical1;

/**
 * Detects Clinic 1 feature flag combinations that must not be used for operational activation.
 *
 * Status delivery is ordered ACCEPTED, DISPATCHED, ARRIVED, PATIENT_BOARDED, COMPLETED. Approving
 * lifecycle delivery without boarding delivery would tell the provider a patient is being collected
 * and then hold the boarding and completion events indefinitely, so the two approvals must match.
 * The flags only record an operator's approval; they never prove that the provider supports a receiver.
 */
final class ActivationConfiguration
{
    /**
     * Incompatible flag combinations, keyed by a stable code. Empty when the integration is off.
     *
     * @return array<string, string>
     */
    public static function conflicts(): array
    {
        if (config('clinical1.enabled') !== true) {
            return [];
        }

        $lifecycleApproved = config('clinical1.lifecycle_delivery_approved') === true;
        $boardingApproved = config('clinical1.boarding_delivery_approved') === true;

        if ($lifecycleApproved && ! $boardingApproved) {
            return ['boarding_delivery_required' => 'Lifecycle status delivery is approved without PATIENT_BOARDED delivery. COMPLETED cannot be delivered without an acknowledged boarding event.'];
        }

        if ($boardingApproved && ! $lifecycleApproved) {
            return ['lifecycle_delivery_required' => 'PATIENT_BOARDED delivery is approved without lifecycle status delivery. Boarding events follow the lifecycle statuses.'];
        }

        return [];
    }

    public static function isCompatible(): bool
    {
        return self::conflicts() === [];
    }
}

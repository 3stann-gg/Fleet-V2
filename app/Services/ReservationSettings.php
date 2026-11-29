<?php

namespace App\Services;

use App\Models\FleetSetting;

class ReservationSettings
{
    /** @return array{requireApproval: bool, allowSameDay: bool, maxAdvanceDays: int, defaultDurationHours: int} */
    public function current(): array
    {
        $settings = FleetSetting::query()->latest('id')->first()?->settings['reservations'] ?? [];

        return [
            'requireApproval' => $settings['requireApproval'] ?? true,
            'allowSameDay' => $settings['allowSameDay'] ?? true,
            'maxAdvanceDays' => max(1, min(365, (int) ($settings['maxAdvanceDays'] ?? 30))),
            'defaultDurationHours' => max(1, min(72, (int) ($settings['defaultDurationHours'] ?? 2))),
        ];
    }

    /** @return array{minimum: string, maximum: string} */
    public function scheduleDateRange(array $settings, bool $emergency = false): array
    {
        $today = now();

        return [
            'minimum' => $emergency || $settings['allowSameDay'] ? $today->toDateString() : $today->copy()->addDay()->toDateString(),
            'maximum' => $today->addDays($settings['maxAdvanceDays'])->toDateString(),
        ];
    }
}

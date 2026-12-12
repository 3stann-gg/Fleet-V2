<?php

namespace App\Services;

use App\Models\FleetSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Saves one maintenance service type or one technician/workshop at a time
 * inside the shared Fleet settings document, leaving every other setting as
 * it is. Work orders store the selected names as text, so entries are never
 * removed: deactivating one only hides it from new work orders.
 */
class MaintenanceCatalogService
{
    public const MAX_ENTRIES = 100;

    /**
     * Service types available before the catalog has ever been saved.
     *
     * @var list<array{id: string, name: string, defaultCost: int, active: bool}>
     */
    public const BUILT_IN_SERVICE_TYPES = [
        ['id' => 'preventive_maintenance', 'name' => 'Preventive Maintenance', 'defaultCost' => 0, 'active' => true],
        ['id' => 'corrective_repair', 'name' => 'Corrective Repair', 'defaultCost' => 0, 'active' => true],
        ['id' => 'inspection', 'name' => 'Inspection', 'defaultCost' => 0, 'active' => true],
        ['id' => 'oil_change', 'name' => 'Oil Change', 'defaultCost' => 0, 'active' => true],
        ['id' => 'tire_service', 'name' => 'Tire Service', 'defaultCost' => 0, 'active' => true],
        ['id' => 'brake_service', 'name' => 'Brake Service', 'defaultCost' => 0, 'active' => true],
        ['id' => 'engine_service', 'name' => 'Engine Service', 'defaultCost' => 0, 'active' => true],
        ['id' => 'other', 'name' => 'Other', 'defaultCost' => 0, 'active' => true],
    ];

    /**
     * Names that maintenance rules recognise (recurrence, plans, intake
     * inspection, classification). Renaming one would silently change what
     * future work orders mean, so these entries keep their names.
     */
    public const RULE_BOUND_SERVICE_TYPE_NAMES = [
        'preventive maintenance', 'inspection', 'oil change', 'corrective repair',
        'corrective maintenance', 'emergency repair',
    ];

    /**
     * Recurring maintenance and maintenance plans need Preventive Maintenance,
     * and second-hand intake needs Inspection, so these stay selectable.
     */
    public const ALWAYS_ACTIVE_SERVICE_TYPE_NAMES = ['preventive maintenance', 'inspection'];

    /**
     * @param  'serviceTypes'|'providers'  $list
     * @param  array<string, mixed>  $entry  Validated entry.
     * @return array{record: FleetSetting, catalog: array{serviceTypes: list<array<string, mixed>>, providers: list<array<string, mixed>>}}
     */
    public function save(string $list, array $entry, int $actorId): array
    {
        $entry = $this->normalize($list, $entry);
        $field = "settings.maintenance.{$list}.0";

        return DB::transaction(function () use ($list, $entry, $field, $actorId): array {
            $record = FleetSetting::query()->latest('id')->lockForUpdate()->first() ?? new FleetSetting;
            $settings = $record->settings ?? [];
            $maintenance = $settings['maintenance'] ?? [];
            abort_unless(is_array($maintenance), 422, 'The stored Maintenance settings are invalid.');

            $catalog = [
                'serviceTypes' => $maintenance['serviceTypes'] ?? self::BUILT_IN_SERVICE_TYPES,
                'providers' => $maintenance['providers'] ?? [],
            ];
            foreach ($catalog as $entries) {
                abort_unless(is_array($entries) && array_is_list($entries), 422, 'The stored maintenance catalog is invalid.');
            }

            $entries = $catalog[$list];
            $index = null;
            foreach ($entries as $key => $existing) {
                if (! is_array($existing)) {
                    continue;
                }
                if (trim((string) ($existing['id'] ?? '')) === $entry['id']) {
                    $index = $key;
                } elseif (Str::lower(trim((string) ($existing['name'] ?? ''))) === Str::lower($entry['name'])) {
                    throw ValidationException::withMessages([
                        "{$field}.name" => $list === 'serviceTypes'
                            ? 'That service type already exists.'
                            : 'That technician or workshop already exists.',
                    ]);
                }
            }

            if ($index === null && count($entries) >= self::MAX_ENTRIES) {
                throw ValidationException::withMessages([
                    "{$field}.id" => 'The catalog already holds the maximum of '.self::MAX_ENTRIES.' entries. Edit or deactivate an existing entry instead.',
                ]);
            }

            $oldEntry = $index === null ? [] : $entries[$index];
            if ($list === 'serviceTypes' && $oldEntry !== []) {
                $this->guardRuleBoundServiceType($oldEntry, $entry, $field);
            }

            $newEntry = array_replace($oldEntry, $entry);
            if ($newEntry === $oldEntry) {
                return ['record' => $record, 'catalog' => $catalog];
            }

            $entries[$index ?? count($entries)] = $newEntry;
            $catalog[$list] = $entries;
            $settings['maintenance'] = array_replace($maintenance, $catalog);
            $record->settings = $settings;
            $record->updated_by = $actorId;
            $record->save();

            $changed = array_filter(
                $newEntry,
                fn ($value, string $key): bool => ! array_key_exists($key, $oldEntry) || $oldEntry[$key] !== $value,
                ARRAY_FILTER_USE_BOTH,
            );
            $auditKey = $list === 'serviceTypes' ? 'maintenanceServiceType' : 'maintenanceProvider';

            AuditLogService::log(
                module: 'Settings',
                action: 'Updated',
                description: $this->describe($list, $oldEntry, $newEntry),
                record: $record,
                oldValues: [$auditKey => $oldEntry === [] ? null : ['id' => $newEntry['id']] + array_intersect_key($oldEntry, $changed)],
                newValues: [$auditKey => ['id' => $newEntry['id']] + $changed],
            );

            return ['record' => $record, 'catalog' => $catalog];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function normalize(string $list, array $entry): array
    {
        $normalized = [
            'id' => trim((string) $entry['id']),
            'name' => Str::squish((string) $entry['name']),
        ];

        if ($list === 'serviceTypes') {
            $cost = round((float) $entry['defaultCost'], 2);
            $normalized['defaultCost'] = floor($cost) === $cost ? (int) $cost : $cost;
        } else {
            $normalized['type'] = (string) $entry['type'];
            $normalized['contractType'] = (string) $entry['contractType'];
        }

        $normalized['active'] = (bool) $entry['active'];

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $oldEntry
     * @param  array<string, mixed>  $entry
     */
    private function guardRuleBoundServiceType(array $oldEntry, array $entry, string $field): void
    {
        $currentName = Str::lower(trim((string) ($oldEntry['name'] ?? '')));

        if (in_array($currentName, self::RULE_BOUND_SERVICE_TYPE_NAMES, true) && Str::lower($entry['name']) !== $currentName) {
            throw ValidationException::withMessages([
                "{$field}.name" => 'This built-in service type keeps its name because maintenance rules depend on it. Add a new service type instead.',
            ]);
        }

        if (in_array($currentName, self::ALWAYS_ACTIVE_SERVICE_TYPE_NAMES, true) && ! $entry['active']) {
            throw ValidationException::withMessages([
                "{$field}.active" => 'This service type stays active because recurring maintenance, maintenance plans and intake inspections need it.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function describe(string $list, array $old, array $new): string
    {
        $subject = $list === 'serviceTypes' ? 'a maintenance service type' : 'a maintenance technician or workshop';

        return match (true) {
            $old === [] => "Added {$subject}.",
            ($old['active'] ?? true) !== false && $new['active'] === false => "Deactivated {$subject}.",
            ($old['active'] ?? true) === false && $new['active'] === true => "Reactivated {$subject}.",
            default => "Updated {$subject}.",
        };
    }
}

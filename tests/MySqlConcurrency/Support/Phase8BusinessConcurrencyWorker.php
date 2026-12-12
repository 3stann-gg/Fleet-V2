<?php

namespace Tests\MySqlConcurrency\Support;

use App\Models\FinanceExpense;
use App\Models\FleetNotification;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\FleetNotificationCheckService;
use App\Services\VehicleOdometerService;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 8B.1 bounded race participants. Each runs in its own process and MySQL session,
 * meets the others at a control-connection barrier, then performs one production operation.
 */
final class Phase8BusinessConcurrencyWorker
{
    /** @var list<string> */
    public const ACTIONS = [
        'p8_odometer_record',
        'p8_finance_submission_hold',
        'p8_fuel_edit',
        'p8_maintenance_reminders',
        'p8_settings_catalog_save',
        'p8_settings_fuel_station_save',
    ];

    /** @var list<string> */
    private const ISOLATION_LEVELS = ['REPEATABLE READ', 'READ COMMITTED'];

    /** Milliseconds the Finance participant keeps its locks after the editor has started. */
    private const FINANCE_HOLD_MILLISECONDS = 600;

    /**
     * @param  array<string, int|string|null>  $payload
     * @return array<string, int|string|null>
     */
    public function run(string $action, array $payload): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException("Unknown Phase 8 concurrency worker action: {$action}");
        }

        $identity = DB::selectOne('SELECT CONNECTION_ID() AS connection_id');

        $result = match ($action) {
            'p8_odometer_record' => $this->recordOdometer($payload),
            'p8_finance_submission_hold' => $this->holdFinanceSubmission($payload),
            'p8_fuel_edit' => $this->editFuel($payload),
            'p8_maintenance_reminders' => $this->checkReminders($payload),
            'p8_settings_catalog_save' => $this->saveSettingsEntry($payload, 'settings.maintenance-catalog.update', [
                'maintenance' => ['providers' => [[
                    'id' => (string) $payload['entry_id'], 'name' => (string) $payload['entry_name'],
                    'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true,
                ]]],
            ]),
            'p8_settings_fuel_station_save' => $this->saveSettingsEntry($payload, 'settings.fuel-stations.update', [
                'fuel' => ['fuelStations' => [[
                    'id' => (string) $payload['entry_id'], 'name' => (string) $payload['entry_name'], 'active' => true,
                ]]],
            ]),
        };

        return ['connection_id' => (int) $identity->connection_id, ...$result];
    }

    /**
     * Applies one reading under the vehicle row lock that every odometer writer takes.
     *
     * @param  array<string, int|string|null>  $payload
     * @return array<string, int|string|null>
     */
    private function recordOdometer(array $payload): array
    {
        $this->wait($payload, 'start');

        try {
            $outcome = DB::transaction(function () use ($payload): string {
                $vehicle = Vehicle::query()->lockForUpdate()->findOrFail((int) $payload['vehicle_id']);

                return app(VehicleOdometerService::class)->record(
                    $vehicle,
                    (string) $payload['reading'],
                    now(),
                    'vehicle_update',
                    'current_odometer',
                );
            });
        } catch (ValidationException) {
            $outcome = 'rejected';
        }

        return ['outcome' => $outcome, 'reading' => (string) $payload['reading']];
    }

    /**
     * Reproduces the database critical section of Finance submission confirmation: the fuel
     * record and then the expense are locked, in that order, and a ready operation is recorded.
     * The provider call happens after commit in production and is not made here.
     *
     * @param  array<string, int|string|null>  $payload
     * @return array<string, int|string|null>
     */
    private function holdFinanceSubmission(array $payload): array
    {
        DB::transaction(function () use ($payload): void {
            $fuelLog = FuelLog::query()->lockForUpdate()->findOrFail((int) $payload['fuel_log_id']);
            $expense = FinanceExpense::query()->where('source_fuel_log_id', $fuelLog->id)->lockForUpdate()->firstOrFail();
            $expense->operations()->create([
                'finance_expense_evidence_version_id' => (int) $payload['evidence_version_id'],
                'revision' => 1, 'kind' => 'submit',
                'payload' => ['fleet_transaction_id' => $expense->fleet_transaction_id, 'total_amount' => '1200.00'],
                'semantic_digest' => hash('sha256', 'p8-concurrent-submit'),
                'actor_id' => (int) $payload['actor_id'], 'state' => 'ready',
            ]);

            $this->wait($payload, 'finance-locked');
            usleep(self::FINANCE_HOLD_MILLISECONDS * 1000);
        });

        return ['outcome' => 'submission_committed'];
    }

    /**
     * Sends the production fuel update request once Finance holds its locks.
     *
     * @param  array<string, int|string|null>  $payload
     * @return array<string, int|string|null>
     */
    private function editFuel(array $payload): array
    {
        Auth::loginUsingId((int) $payload['user_id']);
        $fuelLogId = (int) $payload['fuel_log_id'];
        $request = Request::create(route('fuel.update', $fuelLogId, false), 'PUT', [
            'date' => '2026-12-09', 'refuel_time' => '09:15', 'cost_per_liter' => '65.00', 'fuel_station' => null,
            'receipt_number' => 'B-0002', 'payment_method' => 'Cash', 'notes' => 'Concurrent edit',
        ], server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        $this->wait($payload, 'finance-locked');
        $started = hrtime(true);
        $kernel = app(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $decoded = json_decode($response->getContent(), true);

        return [
            'outcome' => $response->getStatusCode() === 200 ? 'edited' : 'edit_rejected',
            'http_status' => $response->getStatusCode(),
            'message' => is_array($decoded) ? (string) ($decoded['message'] ?? '') : '',
            'elapsed_ms' => (int) ((hrtime(true) - $started) / 1e6),
        ];
    }

    /**
     * Runs the scheduled reminder check for one recipient.
     *
     * @param  array<string, int|string|null>  $payload
     * @return array<string, int|string|null>
     */
    private function checkReminders(array $payload): array
    {
        $user = User::query()->findOrFail((int) $payload['user_id']);
        $this->wait($payload, 'start');
        app(FleetNotificationCheckService::class)->checkMaintenance($user);

        return [
            'outcome' => 'checked',
            'visible' => FleetNotification::query()->where('user_id', $user->id)->count(),
        ];
    }

    /**
     * Sends one production narrow settings save (maintenance catalog or fuel station) as the
     * Fleet Manager, at the requested session isolation level, once every participant is ready.
     *
     * @param  array<string, int|string|null>  $payload
     * @param  array<string, mixed>  $settings
     * @return array<string, int|string|null>
     */
    private function saveSettingsEntry(array $payload, string $routeName, array $settings): array
    {
        $isolation = (string) ($payload['isolation'] ?? 'REPEATABLE READ');

        if (! in_array($isolation, self::ISOLATION_LEVELS, true)) {
            throw new \InvalidArgumentException("Unsupported isolation level: {$isolation}");
        }

        DB::statement("SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}");
        Auth::loginUsingId((int) $payload['user_id']);
        $request = Request::create(route($routeName, absolute: false), 'PUT', ['settings' => $settings], server: [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        $this->wait($payload, 'start');
        $started = hrtime(true);
        $kernel = app(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return [
            'outcome' => $response->getStatusCode() === 200 ? 'saved' : 'save_rejected',
            'elapsed_ms' => (int) ((hrtime(true) - $started) / 1e6),
            'http_status' => $response->getStatusCode(),
            'isolation' => (string) DB::selectOne('SELECT @@transaction_isolation AS level')->level,
        ];
    }

    /** @param array<string, int|string|null> $payload */
    private function wait(array $payload, string $point): void
    {
        DatabaseBarrier::arriveAndWait(
            $payload['barrier'].'-'.$point,
            (string) $payload['participant'],
            (int) $payload['participants'],
        );
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ReportController extends Controller
{
    /**
     * Fields that no report view, browser export or server CSV uses. They are removed from every
     * serialized record, including nested relations, so a report role never receives patient names,
     * contact, licence, receipt or payment details its reports do not need.
     *
     * @var array<class-string<Model>, list<string>>
     */
    private const UNREPORTED_FIELDS = [
        Driver::class => ['license_number', 'contact_number', 'email', 'address', 'emergency_contact', 'notes', 'photo', 'user_id'],
        Reservation::class => ['patient_name', 'contact_number', 'notes'],
        FuelLog::class => ['receipt_number', 'payment_method', 'notes'],
    ];

    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless(
            $user?->hasPermission('reports.view'),
            403
        );

        $reportPermissions = [
            'role' => $user->role,

            'canExport' => $user->hasPermission('reports.export'),

            'departmentScoped' => $user->hasRole('department_head'),

            'operationalOnly' => $user->hasRole('dispatcher'),

            'maintenanceLimited' => $user->hasRole('maintenance'),

            'viewOnly' => ! $user->hasPermission('reports.export'),

            'canOpenVehicles' => $user->canViewModule('vehicles'),
            'canOpenDispatch' => $user->canViewModule('dispatch'),
            'canOpenDrivers' => $user->canViewModule('drivers'),
            'canOpenReservations' => $user->canViewModule('reservations'),
            'canOpenMaintenance' => $user->canViewModule('maintenance'),
            'canOpenFuel' => $user->canViewModule('fuel'),

            'allowedReportTypes' => $this->allowedReportTypes(
                $user->role
            ),
        ];

        return view(
            'reports.index',
            compact('reportPermissions')
        );
    }

    public function data(Request $request)
    {
        $user = $request->user();

        abort_unless(
            $user?->hasPermission('reports.view'),
            403
        );

        /*
        |--------------------------------------------------------------------------
        | Default Empty Sources
        |--------------------------------------------------------------------------
        */
        $vehicles = collect();
        $drivers = collect();
        $reservations = collect();
        $dispatches = collect();
        $maintenance = collect();
        $fuel = collect();

        /*
        |--------------------------------------------------------------------------
        | Fleet Manager / IT Admin
        |--------------------------------------------------------------------------
        |
        | Full report datasets.
        |
        | Report retrieval is read-only; export is authorized separately.
        |--------------------------------------------------------------------------
        */
        if (
            $user->hasRole(
                'fleet_manager',
                'it_admin'
            )
        ) {
            $vehicles = Vehicle::query()
                ->with('drivers')
                ->get();

            $drivers = Driver::query()
                ->with('vehicle')
                ->get();

            $reservations = Reservation::query()
                ->with([
                    'vehicle',
                    'driver',
                    'routePlan',
                    'requester:id,name',
                ])
                ->get();

            $dispatches = Dispatch::query()
                ->with([
                    'reservation.vehicle',
                    'reservation.driver',
                    'reservation.routePlan',
                ])
                ->get();

            $maintenance = Maintenance::query()
                ->with('vehicle')
                ->get();

            $fuel = FuelLog::query()
                ->with([
                    'vehicle',
                    'driver',
                ])
                ->get();
        }

        /*
        |--------------------------------------------------------------------------
        | Dispatcher
        |--------------------------------------------------------------------------
        |
        | Operational reports only.
        | No raw Fuel / Maintenance financial datasets.
        |--------------------------------------------------------------------------
        */
        elseif ($user->hasRole('dispatcher')) {

            $vehicles = Vehicle::query()
                ->with('drivers')
                ->get();

            $drivers = Driver::query()
                ->with('vehicle')
                ->get();

            $reservations = Reservation::query()
                ->with([
                    'vehicle',
                    'driver',
                    'routePlan',
                    'requester:id,name',
                ])
                ->get();

            $dispatches = Dispatch::query()
                ->with([
                    'reservation.vehicle',
                    'reservation.driver',
                    'reservation.routePlan',
                ])
                ->get();
        }

        /*
        |--------------------------------------------------------------------------
        | Maintenance
        |--------------------------------------------------------------------------
        |
        | Limited to vehicle condition / maintenance / fuel reporting.
        |--------------------------------------------------------------------------
        */
        elseif ($user->hasRole('maintenance')) {

            $vehicles = Vehicle::query()
                ->with('drivers')
                ->get();

            $maintenance = Maintenance::query()
                ->with('vehicle')
                ->get();

            $fuel = FuelLog::query()
                ->with([
                    'vehicle',
                    'driver',
                ])
                ->get();
        }

        /*
        |--------------------------------------------------------------------------
        | Department Head
        |--------------------------------------------------------------------------
        |
        | Reports are scoped to the user's own department.
        |--------------------------------------------------------------------------
        */
        elseif ($user->hasRole('department_head')) {

            /*
            |--------------------------------------------------------------------------
            | IMPORTANT
            |--------------------------------------------------------------------------
            |
            | Assumes the users table has:
            |
            | department
            |
            | If your actual field has another name, replace this one line.
            |--------------------------------------------------------------------------
            */
            $department =
                $user->department ?? null;

            if (! $department) {
                return response()->json([
                    'vehicles' => [],
                    'drivers' => [],
                    'reservations' => [],
                    'dispatches' => [],
                    'maintenance' => [],
                    'fuel' => [],

                    'scope' => [
                        'department' => null,
                        'allowedReportTypes' => $this->allowedReportTypes(
                            $user->role
                        ),
                    ],
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Vehicles
            |--------------------------------------------------------------------------
            */
            $vehicles = Vehicle::query()
                ->with('drivers')
                ->where(
                    'department',
                    $department
                )
                ->get();

            /*
            |--------------------------------------------------------------------------
            | Reservations
            |--------------------------------------------------------------------------
            |
            | We filter after loading so Reservation.department / RoutePlan
            | fallback logic remains compatible with the existing project.
            |--------------------------------------------------------------------------
            */
            $reservations = Reservation::query()
                ->with([
                    'vehicle',
                    'driver',
                    'routePlan',
                    'requester:id,name',
                ])
                ->get()
                ->filter(function ($reservation) use ($department) {

                    return
                        $reservation->department === $department ||

                        $reservation->routePlan?->department ===
                            $department ||

                        $reservation->vehicle?->department ===
                            $department;
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Dispatch
            |--------------------------------------------------------------------------
            */
            $dispatches = Dispatch::query()
                ->with([
                    'reservation.vehicle',
                    'reservation.driver',
                    'reservation.routePlan',
                ])
                ->get()
                ->filter(function ($dispatch) use ($department) {

                    $reservation =
                        $dispatch->reservation;

                    return
                        $reservation?->department ===
                            $department ||

                        $reservation?->routePlan?->department ===
                            $department ||

                        $reservation?->vehicle?->department ===
                            $department;
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Maintenance
            |--------------------------------------------------------------------------
            */
            $maintenance = Maintenance::query()
                ->with('vehicle')
                ->get()
                ->filter(
                    fn ($record) => $record->vehicle?->department ===
                            $department
                )
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Fuel
            |--------------------------------------------------------------------------
            */
            $fuel = FuelLog::query()
                ->with([
                    'vehicle',
                    'driver',
                ])
                ->get()
                ->filter(
                    fn ($record) => $record->vehicle?->department ===
                            $department
                )
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Drivers
            |--------------------------------------------------------------------------
            */
            $vehicleIds = $vehicles
                ->pluck('id')
                ->map(
                    fn ($id) => (string) $id
                );

            $drivers = Driver::query()
                ->with('vehicle')
                ->get()
                ->filter(
                    fn ($driver) => $driver->assigned_vehicle_id &&
                        $vehicleIds->contains(
                            (string)
                            $driver->assigned_vehicle_id
                        )
                )
                ->values();
        }

        return response()->json([
            'vehicles' => $this->minimized($vehicles),

            'drivers' => $this->minimized($drivers),

            'reservations' => $this->minimized($reservations),

            'dispatches' => $this->minimized($dispatches),

            'maintenance' => $this->minimized($maintenance),

            'fuel' => $this->minimized($fuel),

            'scope' => [
                'department' => $user->hasRole(
                    'department_head'
                )
                        ? ($user->department ?? null)
                        : null,

                'allowedReportTypes' => $this->allowedReportTypes(
                    $user->role
                ),

                'operationalOnly' => $user->hasRole(
                    'dispatcher'
                ),

                'maintenanceLimited' => $user->hasRole(
                    'maintenance'
                ),

                'viewOnly' => ! $user->hasPermission('reports.export'),
            ],
        ]);
    }

    /**
     * @param  Collection<int, Model>  $records
     * @return Collection<int, Model>
     */
    private function minimized(Collection $records): Collection
    {
        $records->each(fn (Model $record) => $this->hideUnreportedFields($record));

        return $records->values();
    }

    private function hideUnreportedFields(Model $record): void
    {
        $record->makeHidden(self::UNREPORTED_FIELDS[$record::class] ?? []);

        foreach ($record->getRelations() as $related) {
            if ($related instanceof Model) {
                $this->hideUnreportedFields($related);
            } elseif ($related instanceof Collection) {
                $related->each(function (mixed $item): void {
                    if ($item instanceof Model) {
                        $this->hideUnreportedFields($item);
                    }
                });
            }
        }
    }

    private function allowedReportTypes(
        string $role
    ): array {
        return match ($role) {

            /*
            |--------------------------------------------------------------------------
            | Dispatcher
            |--------------------------------------------------------------------------
            */
            'dispatcher' => [
                'overview',
                'utilization',
                'trips',
                'reservations',
                'drivers',
            ],

            /*
            |--------------------------------------------------------------------------
            | Maintenance
            |--------------------------------------------------------------------------
            */
            'maintenance' => [
                'overview',
                'utilization',
                'maintenance',
                'fuel',
            ],

            /*
            |--------------------------------------------------------------------------
            | Fleet Manager /
            | Department Head / IT Admin
            |--------------------------------------------------------------------------
            */
            default => [
                'overview',
                'utilization',
                'trips',
                'reservations',
                'maintenance',
                'fuel',
                'drivers',
            ],
        };
    }
}

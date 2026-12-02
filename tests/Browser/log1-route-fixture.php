<?php

declare(strict_types=1);

use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\InternalRouteEstimateAttestationService;
use App\Support\Log1ReservationIdentity;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

$project = dirname(__DIR__, 2);
$scratch = realpath((string) getenv('FLEET_BROWSER_TEST_ROOT'));
$parent = realpath($project.'/storage/framework/testing');
if ($scratch === false || dirname($scratch) !== $parent || ! str_starts_with(basename($scratch), 'log1-browser-')
    || ! is_dir($scratch.'/environment') || ! is_file($scratch.'/fleet.sqlite')) {
    throw new RuntimeException('An isolated LOG 1 browser test database is required.');
}

if (PHP_SAPI === 'cli-server') {
    $public = realpath($project.'/public');
    $file = realpath($public.rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)));
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
        http_response_code(403);

        return;
    }
    if ($file && str_starts_with($file, $public.DIRECTORY_SEPARATOR) && is_file($file) && ! preg_match('/\.(php|ini|env)$/i', $file)) {
        return false;
    }
    $_SERVER['SCRIPT_FILENAME'] = $project.'/public/index.php';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
}

$fixture = json_decode(file_get_contents($scratch.'/settings.json'), true, flags: JSON_THROW_ON_ERROR);
$settings = [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => $fixture['key'], 'APP_PREVIOUS_KEYS' => '',
    'APP_URL' => $fixture['origin'], 'APP_TIMEZONE' => 'Asia/Manila', 'APP_MAINTENANCE_DRIVER' => 'file',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $scratch.'/fleet.sqlite', 'DB_URL' => '', 'DB_FOREIGN_KEYS' => 'true',
    'SESSION_DRIVER' => 'file', 'SESSION_COOKIE' => 'fleet_log1_browser_test', 'SESSION_DOMAIN' => '', 'SESSION_SECURE_COOKIE' => 'false',
    'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'log', 'MAIL_LOG_CHANNEL' => 'single',
    'LOG_CHANNEL' => 'single', 'BROADCAST_CONNECTION' => 'null', 'BCRYPT_ROUNDS' => '4',
    'LOG1_INTEGRATION_ENABLED' => 'false', 'LOG1_DELIVERY_BOOKING_ENABLED' => 'false', 'LOG1_API_BASE_URL' => '',
    'LOG1_OUTBOUND_API_KEY' => '', 'LOG1_INBOUND_KEYS' => '{}', 'LOG2_SUPPLIER_PICKUPS_ENABLED' => 'false',
    'TOMTOM_API_KEY' => '', 'GEMINI_API_KEY' => '', 'FLEET_ROUTE_PLANNED_DEPARTURE_ENABLED' => 'false',
    'FLEET_ROUTE_PLANNED_PROOF_ISSUANCE_ENABLED' => 'false', 'FLEET_ROUTE_PLANNED_APPLY_ENABLED' => 'false',
    'FLEET_ROUTE_PLANNED_SAVE_ENABLED' => 'false', 'FLEET_ROUTE_PROVENANCE_RECORDING_ENABLED' => 'false',
];
foreach (['CONFIG', 'ROUTES', 'PACKAGES', 'SERVICES', 'EVENTS'] as $cache) {
    $settings["APP_{$cache}_CACHE"] = $scratch.'/bootstrap/'.strtolower($cache).'.php';
}
foreach ($settings as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
require $project.'/vendor/autoload.php';
$app = require $project.'/bootstrap/app.php';
$app->useEnvironmentPath($scratch.'/environment');
$app->useStoragePath($scratch.'/app-storage');
$app->addAbsoluteCachePathPrefix(substr($scratch, 0, 3));
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'sqlite' || config('database.connections.sqlite.url')
    || config('database.connections.sqlite.database') !== $settings['DB_DATABASE']) {
    throw new RuntimeException('The application database escaped the browser test sandbox.');
}
config([
    'database.connections' => ['sqlite' => config('database.connections.sqlite')],
    'logging.channels.single.path' => $scratch.'/app-storage/logs/laravel.log',
    'mail.mailers.log.channel' => 'single',
    'view.compiled' => $scratch.'/app-storage/framework/views',
    'session.files' => $scratch.'/app-storage/framework/sessions',
    'cache.stores.file.path' => $scratch.'/app-storage/framework/cache/data',
    'cache.stores.file.lock_path' => $scratch.'/app-storage/framework/cache/data',
    'services.log1.internal_route_facilities' => [],
]);
if (realpath(DB::selectOne('PRAGMA database_list')->file) !== realpath($scratch.'/fleet.sqlite')) {
    throw new RuntimeException('The active database escaped the browser test sandbox.');
}
Http::preventStrayRequests();

if (PHP_SAPI === 'cli-server') {
    $app->handleRequest(Request::capture());

    return;
}

if (($argv[1] ?? '') === 'verify') {
    $estimated = RoutePlan::where('route_number', 'SYN-BROWSER-OPTIMIZE')->firstOrFail();
    $attestations = DB::table('internal_route_estimate_attestations')->where('route_plan_id', $estimated->id)->get();
    $provenance = DB::table('route_estimate_provenances')->where('route_plan_id', $estimated->id)->where('current_marker', 1)->first();
    echo json_encode([
        'dispatches' => DB::table('dispatch')->get(['reservation_id', 'trip_status']),
        'patientName' => Reservation::where('reservation_number', 'SYN-BROWSER-DISPATCH')->value('patient_name'),
        'measurement' => [
            'status' => $estimated->status,
            'distance' => $estimated->estimated_distance,
            'minutes' => $estimated->estimated_time,
            'revision' => $estimated->estimate_revision,
            'provenanceLinked' => $provenance?->calculation_mode === 'manual'
                && (int) $provenance->saved_route_revision === $estimated->estimate_revision
                && (int) $attestations->first()?->route_estimate_provenance_id === (int) $provenance->id
                && (int) $attestations->first()?->estimate_revision === $estimated->estimate_revision,
            'attestations' => $attestations->count(),
            'audits' => DB::table('audit_logs')->where('auditable_type', RoutePlan::class)
                ->where('auditable_id', $estimated->id)->where('action', 'Attested Internal Estimate')->count(),
        ],
    ], JSON_THROW_ON_ERROR);

    return;
}
if (($argv[1] ?? '') !== 'seed' || Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
    throw new RuntimeException('Could not migrate the disposable browser database.');
}

foreach ($fixture['accounts'] as $role => $account) {
    User::factory()->create(['role' => $role, 'status' => 'active', 'email' => $account['email'],
        'password' => Hash::make($account['password']), 'email_verified_at' => now(), 'department' => 'Logistics']);
}
$dispatcher = User::where('role', 'dispatcher')->firstOrFail();
Auth::setUser($dispatcher);
$vehicle = Vehicle::create([
    'plate_number' => 'SYN-BROWSER', 'vehicle_type' => 'Service Vehicle', 'lto_vehicle_category' => 'M1',
    'department' => 'Logistics', 'brand' => 'Synthetic', 'model' => 'Van', 'capacity' => 4, 'status' => 'Available',
    'powertrain_type' => 'gasoline', 'fuel_type' => 'Gasoline', 'tank_capacity' => 50, 'current_fuel' => 35,
    'current_odometer' => 100, 'transmission_type' => 'automatic', 'insurance_expiry' => now()->addYear()->toDateString(),
    'readiness_status' => 'ready',
]);
$driver = Driver::create([
    'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => 'SYN-BROWSER', 'license_class' => 'Professional',
    'clutch_authorization' => 'AT', 'license_expiry' => now()->addYear()->toDateString(), 'contact_number' => '09000000000',
    'email' => 'driver@fleet-browser.example.invalid', 'assigned_vehicle_id' => $vehicle->id, 'status' => 'Available',
]);
$driver->licenseCodes()->create(['code' => 'B']);
DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);
$fixtures = [];
foreach (['OPTIMIZE' => '09:15:00', 'DISPATCH' => '10:15:00', 'INVALID' => '11:15:00'] as $case => $time) {
    $number = 'SYN-BROWSER-'.$case;
    $origin = 'Synthetic Campus Warehouse';
    $receiving = 'Synthetic Ward Receiving Point';
    $date = now()->addDays(5)->toDateString();
    $reservation = Reservation::create([
        'reservation_number' => $number, 'request_type' => 'medical_supply_delivery', 'patient_name' => null,
        'department' => 'Synthetic Department', 'pickup_location' => $origin, 'destination' => 'Synthetic Campus',
        'priority' => 'urgent', 'status' => 'Approved', 'schedule_date' => $date, 'schedule_time' => $time,
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);
    $reservation->forceFill(['log1_delivery_identity' => Log1ReservationIdentity::digest('log1-staging', $number)])->save();
    DB::table('log1_delivery_reservations')->insert([
        'source' => 'log1-staging', 'delivery_id' => $number, 'reservation_id' => $reservation->id,
        'receiving_point' => $receiving, 'intent_digest' => str_repeat('a', 64),
    ]);
    $route = RoutePlan::create([
        'route_number' => $number, 'reservation_id' => $reservation->id, 'status' => 'Planned', 'priority' => 'urgent',
        'department' => 'Logistics', 'departure_date' => $date, 'departure_time' => $time, 'origin' => $origin, 'destination' => $receiving,
    ])->refresh();
    if ($case === 'DISPATCH') {
        $service = app(InternalRouteEstimateAttestationService::class);
        $service->submitManualEstimate($route, $dispatcher, $route->estimate_revision, [
            'review_snapshot' => $service->reviewSnapshot($route), 'estimated_distance' => '0.24', 'estimated_time' => 7,
            'measurement_method' => 'on_site_measurement', 'same_campus_confirmed' => true,
            'verification_notes' => 'Synthetic corridor measurement fixture for the Chrome regression.',
        ]);
    }
    if ($case !== 'OPTIMIZE') {
        $route->update(['status' => 'Ready For Dispatch']);
    }
    $fixtures[$case] = ['reservation' => $reservation->id, 'route' => $route->id];
}
$pending = Reservation::create([
    'reservation_number' => 'SYN-BROWSER-STATUS',
    'request_type' => 'medical_supply_delivery',
    'department' => 'Logistics',
    'pickup_location' => 'Synthetic Campus Warehouse',
    'destination' => 'Synthetic Campus',
    'priority' => 'urgent',
    'status' => 'Pending',
    'schedule_date' => now()->addDays(5)->toDateString(),
    'schedule_time' => '12:15:00',
]);
$pending->forceFill(['log1_delivery_identity' => Log1ReservationIdentity::digest('log1-staging', 'SYN-BROWSER-STATUS')])->save();
DB::table('log1_delivery_reservations')->insert([
    'source' => 'log1-staging', 'delivery_id' => 'SYN-BROWSER-STATUS', 'reservation_id' => $pending->id,
    'receiving_point' => 'Synthetic Ward Receiving Point', 'intent_digest' => str_repeat('a', 64),
]);
$fixtures['RESERVATION_STATUS'] = $pending->id;

echo json_encode($fixtures, JSON_THROW_ON_ERROR);

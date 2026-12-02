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
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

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
$maria = $fixture['maria'] ?? null;
$supplier = $fixture['supplier'] ?? false;
$credential = 'browser-rehearsal.'.hash('sha256', $fixture['key']);
$timestampMigration = '2026_12_02_000001_add_actual_trip_timestamps_to_dispatch';
$timestampPath = 'database/migrations/'.$timestampMigration.'.php';
$settings = [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => $fixture['key'], 'APP_PREVIOUS_KEYS' => '',
    'APP_URL' => $fixture['origin'], 'APP_TIMEZONE' => 'Asia/Manila', 'APP_MAINTENANCE_DRIVER' => 'file',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $scratch.'/fleet.sqlite', 'DB_URL' => '', 'DB_FOREIGN_KEYS' => 'true',
    'PRIVATE_TRIP_PROOF_STORAGE' => 'database',
    'SESSION_DRIVER' => 'file', 'SESSION_COOKIE' => 'fleet_log1_browser_test', 'SESSION_DOMAIN' => '', 'SESSION_SECURE_COOKIE' => 'false',
    'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'log', 'MAIL_LOG_CHANNEL' => 'single',
    'LOG_CHANNEL' => 'single', 'BROADCAST_CONNECTION' => 'null', 'BCRYPT_ROUNDS' => '4',
    'LOG1_INTEGRATION_ENABLED' => 'false', 'LOG1_DELIVERY_BOOKING_ENABLED' => 'false', 'LOG1_API_BASE_URL' => '',
    'LOG1_OUTBOUND_API_KEY' => '', 'LOG1_INBOUND_KEYS' => '{}', 'LOG2_SUPPLIER_PICKUPS_ENABLED' => 'false',
    'TOMTOM_API_KEY' => '', 'GEMINI_API_KEY' => '', 'FLEET_ROUTE_PLANNED_DEPARTURE_ENABLED' => 'false',
    'FLEET_ROUTE_PLANNED_PROOF_ISSUANCE_ENABLED' => 'false', 'FLEET_ROUTE_PLANNED_APPLY_ENABLED' => 'false',
    'FLEET_ROUTE_PLANNED_SAVE_ENABLED' => 'false', 'FLEET_ROUTE_PROVENANCE_RECORDING_ENABLED' => 'false',
];
if ($maria !== null) {
    if (! preg_match('/\Afleet_log1_rehearsal_[a-f0-9]{16}\z/', $maria['database'])
        || ! is_int($maria['port']) || $maria['port'] < 1024 || $maria['port'] > 65535
        || ! preg_match('/\A[a-f0-9]{48}\z/', $maria['password']) || ! preg_match('/\A[a-f0-9]{48}\z/', $maria['marker'])) {
        throw new RuntimeException('The disposable MariaDB connection is invalid.');
    }
    $settings = array_replace($settings, [
        'DB_CONNECTION' => 'mariadb', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $maria['port'],
        'DB_DATABASE' => $maria['database'], 'DB_USERNAME' => 'fleet_rehearsal', 'DB_PASSWORD' => $maria['password'], 'DB_SOCKET' => '',
        'LOG1_INTEGRATION_ENABLED' => 'true', 'LOG1_API_BASE_URL' => 'https://supply-staging-hims2.hostforgeplatforms.com/api/v1/integrations',
    ]);
}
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
$connection = config('database.connections.'.$settings['DB_CONNECTION']);
if (! $app->environment('testing') || config('database.default') !== $settings['DB_CONNECTION'] || $connection['url']
    || $connection['database'] !== $settings['DB_DATABASE'] || ($maria !== null && ($connection['host'] !== '127.0.0.1'
        || (int) $connection['port'] !== $maria['port'] || $connection['username'] !== 'fleet_rehearsal' || $connection['unix_socket'] !== ''))) {
    throw new RuntimeException('The application database escaped the browser test sandbox.');
}
config([
    'database.connections' => [$settings['DB_CONNECTION'] => $connection],
    'logging.channels.single.path' => $scratch.'/app-storage/logs/laravel.log',
    'mail.mailers.log.channel' => 'single',
    'view.compiled' => $scratch.'/app-storage/framework/views',
    'session.files' => $scratch.'/app-storage/framework/sessions',
    'cache.stores.file.path' => $scratch.'/app-storage/framework/cache/data',
    'cache.stores.file.lock_path' => $scratch.'/app-storage/framework/cache/data',
    'services.log1.internal_route_facilities' => [],
]);
if ($maria !== null) {
    $identity = DB::selectOne('SELECT VERSION() AS version, DATABASE() AS db, @@default_storage_engine AS engine');
    if (! preg_match('/\A11\.8\.8-MariaDB\b/', $identity->version) || $identity->db !== $maria['database']
        || $identity->engine !== 'InnoDB' || DB::table('rehearsal_guard')->value('marker') !== $maria['marker']) {
        throw new RuntimeException('The active database is outside the disposable MariaDB instance.');
    }
    config(['services.log1.inbound.keys' => [
        'browser-rehearsal' => ['digest' => hash('sha256', explode('.', $credential, 2)[1]), 'scopes' => ['transport:read'],
            'expires_at' => now()->addHour()->timestamp, 'revoked' => false],
        'browser-unscoped' => ['digest' => hash('sha256', explode('.', $credential, 2)[1]), 'scopes' => [],
            'expires_at' => now()->addHour()->timestamp, 'revoked' => false],
    ]]);
} elseif (realpath(DB::selectOne('PRAGMA database_list')->file) !== realpath($scratch.'/fleet.sqlite')) {
    throw new RuntimeException('The active database escaped the browser test sandbox.');
}
Http::preventStrayRequests();

if (! $supplier && PHP_SAPI === 'cli-server' && str_starts_with($_SERVER['REQUEST_URI'], '/reservation/log1-deliveries')) {
    $base = 'https://supply-staging-hims2.hostforgeplatforms.com/api/v1/integrations';
    config(['services.log1.enabled' => true, 'services.log1.delivery_booking_enabled' => true,
        'services.log1.outbound.base_url' => $base, 'services.log1.outbound.key' => 'synthetic-browser-only']);
    Http::fake([$base.'/fleet/deliveries/SYN-BROWSER-OPTIMIZE' => Http::response(['data' => [
        'delivery_id' => 'SYN-BROWSER-OPTIMIZE', 'status' => 'ready_for_scheduling', 'supply_status' => 'issued',
        'department' => 'Synthetic Department', 'urgency' => 'urgent', 'required_date' => now()->addDays(7)->toDateString(),
        'issued_at' => '2026-11-24T04:40:11Z', 'acknowledged_at' => null, 'delivery_method' => 'fleet',
        'destination' => ['department' => 'Synthetic Department', 'location' => 'Synthetic Ward Receiving Point', 'address' => 'Synthetic Campus'],
        'items' => [['sku' => 'SYN-01', 'name' => 'Synthetic Item', 'quantity' => 1, 'unit' => 'Box', 'pickup_location' => 'Synthetic Campus Warehouse']],
    ]])]);
}

if ($supplier) {
    if (PHP_SAPI === 'cli-server' && $_SERVER['REQUEST_URI'] === '/route-planning/traffic-route') {
        config(['services.tomtom.key' => 'synthetic-traffic-browser-test']);
        Http::fake(['https://api.tomtom.com/routing/1/calculateRoute/14.123,121.123:14.124,121.124/json*' => Http::response([
            'routes' => [['summary' => ['lengthInMeters' => 3000, 'travelTimeInSeconds' => 900],
                'legs' => [['points' => [['latitude' => 14.123, 'longitude' => 121.123], ['latitude' => 14.124, 'longitude' => 121.124]]]]]],
        ])]);
    }
    config([
        'services.log2.supplier_pickups.enabled' => true,
        'services.log2.supplier_pickups.booking_enabled' => true,
        'services.log2.supplier_pickups.status_enabled' => true,
        'services.log2.supplier_pickups.destinations' => ['Synthetic Receiving Dock' => '2 Synthetic Road'],
        'services.log2.supplier_pickups.inbound.keys.browser-rehearsal' => [
            'digest' => hash('sha256', explode('.', $credential, 2)[1]), 'scopes' => ['supplier-pickups:read'],
            'expires_at' => now()->addHour()->timestamp, 'revoked' => false,
        ],
    ]);
    if (PHP_SAPI === 'cli-server' && str_starts_with($_SERVER['REQUEST_URI'], '/reservation/supplier-pickups')) {
        config(['services.log1.outbound.base_url' => 'https://supply.djnrmhs.com/api/v1/integrations', 'services.log1.outbound.key' => 'synthetic-browser-only']);
        $pickup = ['delivery_id' => 'SYN-Provider-001', 'asn_number' => 'ASN-Browser-01', 'delivery_type' => 'supplier_pickup',
            'purchase_order_number' => 'SYN-PO', 'status' => 'ready_for_pickup', 'expected_arrival_date' => now()->addDays(10)->toDateString(),
            'supplier' => ['name' => 'Synthetic supplier', 'pickup_address' => '1 Synthetic Road', 'pickup_location' => 'Synthetic Bay'],
            'destination' => ['facility' => 'Synthetic Receiving Dock'], 'is_cold_chain' => false,
            'items' => [['sku' => 'SYN-01', 'name' => 'Synthetic item', 'quantity' => 2, 'unit' => 'Box']]];
        Http::fake([
            'https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups?*' => Http::response([
                'data' => [$pickup], 'current_page' => 1, 'per_page' => 25, 'from' => 1, 'to' => 1, 'last_page' => 1, 'total' => 1,
            ]),
            'https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups/ASN-Browser-01' => Http::response(['data' => $pickup]),
        ]);
    }
}

if (PHP_SAPI === 'cli-server') {
    if (($maria !== null || $supplier) && str_starts_with($_SERVER['REQUEST_URI'], '/api/v1/integrations/')) {
        $_SERVER['HTTPS'] = 'on';
        config(['services.log1.inbound.shipment_links' => ['284' => (string) Reservation::where('shipment_id', '284')->value('id')]]);
    }
    $race = $_SERVER['HTTP_X_FLEET_TEST_RACE'] ?? '';
    if ($maria !== null && preg_match('/\A([a-f0-9]{16})-(a|b)\z/', $race, $matches)) {
        $booking = str_ends_with($_SERVER['REQUEST_URI'], '/reservation');
        $table = $_SERVER['REQUEST_URI'] === '/dispatch' ? 'reservations' : 'dispatch';
        DB::connection()->beforeExecuting(function (string $sql) use ($table, $booking, $supplier, $matches, $scratch): void {
            $matched = $booking ? str_starts_with($sql, $supplier ? 'insert ignore into `supplier_pickup_reservations`' : 'insert into `log1_delivery_reservations`')
                : str_contains($sql, 'from `'.$table.'`') && str_ends_with($sql, 'for update');
            if (! $matched) {
                return;
            }
            $barrier = $scratch.'/race-'.$matches[1];
            file_put_contents($barrier.'-'.$matches[2], (string) getmypid());
            $deadline = microtime(true) + 8;
            $peer = $barrier.'-'.($matches[2] === 'a' ? 'b' : 'a');
            do {
                if (is_file($peer) && (int) file_get_contents($peer) !== getmypid()) {
                    return;
                }
                usleep(20000);
                clearstatcache(true, $peer);
            } while (microtime(true) < $deadline);

            throw new RuntimeException('Independent workers did not meet at the lifecycle row lock.');
        });
    }
    $app->handleRequest(Request::capture());

    return;
}

if ($supplier && ($argv[1] ?? '') === 'verify-supplier') {
    $link = DB::table('supplier_pickup_reservations')->sole();
    $dispatch = DB::table('dispatch')->where('reservation_id', $link->reservation_id)->sole();
    echo json_encode([
        'asn' => $link->asn_number, 'delivery' => $link->delivery_id, 'status' => $dispatch->trip_status,
        'checklists' => DB::table('pre_trip_checklists')->where('dispatch_id', $dispatch->id)->count(),
        'logs' => DB::table('trip_logs')->where('dispatch_id', $dispatch->id)->count(),
        'privateFiles' => DB::table('private_trip_proofs')->where('path', 'like', 'db:log2-trip-logs/%')->count(),
        'publicFiles' => count(Storage::disk('public')->allFiles('log2-trip-logs')),
    ], JSON_THROW_ON_ERROR);

    return;
}

if ($maria !== null && ($argv[1] ?? '') === 'verify-race') {
    $dispatch = DB::table('dispatch')->where('dispatch_number', '!=', 'SYN-HISTORICAL')->sole();
    DB::table('migrations')->where('migration', $timestampMigration)->delete();
    if (Artisan::call('migrate', ['--path' => [$timestampPath], '--force' => true]) !== 0
        || (array) DB::table('dispatch')->where('id', $dispatch->id)->sole() !== (array) $dispatch
        || DB::table('migrations')->where('migration', $timestampMigration)->count() !== 1) {
        throw new RuntimeException('Retry after DDL committed did not preserve live trip timestamps.');
    }
    echo json_encode([
        'status' => $dispatch->trip_status,
        'chronological' => $dispatch->started_at !== null && $dispatch->arrived_at !== null && $dispatch->completed_at !== null
            && $dispatch->started_at <= $dispatch->arrived_at && $dispatch->arrived_at <= $dispatch->completed_at,
        'checklists' => DB::table('pre_trip_checklists')->where('dispatch_id', $dispatch->id)->count(),
        'logs' => DB::table('trip_logs')->where('dispatch_id', $dispatch->id)->count(),
        'privateFiles' => DB::table('private_trip_proofs')->where('path', 'like', 'db:log1-trip-logs/%')->count(),
        'publicFiles' => count(Storage::disk('public')->allFiles('log1-trip-logs')),
    ], JSON_THROW_ON_ERROR);

    return;
}

if ($maria !== null && in_array($argv[1] ?? '', ['stale-attestation', 'restore-attestation'], true)) {
    $route = RoutePlan::where('route_number', 'SYN-BROWSER-OPTIMIZE')->sole();
    $revision = DB::table('internal_route_estimate_attestations')->where('route_plan_id', $route->id)->sole()->estimate_revision;
    $route->forceFill(['estimate_revision' => $revision + (int) ($argv[1] === 'stale-attestation')])->save();
    echo json_encode($route->estimate_revision, JSON_THROW_ON_ERROR);

    return;
}

if (($argv[1] ?? '') === 'verify') {
    $estimated = RoutePlan::where('route_number', 'SYN-BROWSER-OPTIMIZE')->firstOrFail();
    $attestations = DB::table('internal_route_estimate_attestations')->where('route_plan_id', $estimated->id)->get();
    $provenance = DB::table('route_estimate_provenances')->where('route_plan_id', $estimated->id)->where('current_marker', 1)->first();
    echo json_encode([
        'dispatches' => DB::table('dispatch')->where('dispatch_number', '!=', 'SYN-HISTORICAL')->get(['reservation_id', 'trip_status']),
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

if (($argv[1] ?? '') === 'status-matrix') {
    $ids = [];
    foreach (['Pending', 'Approved', 'Scheduled', 'Completed', 'Rejected', 'Cancelled'] as $status) {
        $reservation = Reservation::create([
            'reservation_number' => 'SYN-STATUS-'.$status, 'request_type' => $supplier ? 'supplier_pickup' : 'medical_supply_delivery',
            'pickup_location' => 'Synthetic Origin', 'destination' => 'Synthetic Destination', 'department' => 'Logistics',
            'schedule_date' => now()->addDay()->toDateString(), 'schedule_time' => '09:00:00', 'priority' => 'routine', 'status' => $status,
        ]);
        $identifier = 'SYN-STATUS-'.$status;
        if ($supplier) {
            DB::table('supplier_pickup_reservations')->insert([
                'asn_key' => hash('sha256', $identifier), 'delivery_key' => hash('sha256', 'delivery-'.$identifier),
                'asn_number' => $identifier, 'delivery_id' => 'delivery-'.$identifier, 'intent_digest' => str_repeat('a', 64),
                'pickup_point' => 'Synthetic Point', 'receiving_facility' => 'Synthetic Facility', 'reservation_id' => $reservation->id,
            ]);
        } else {
            $reservation->forceFill(['log1_delivery_identity' => Log1ReservationIdentity::digest('log1-staging', $identifier)])->save();
            DB::table('log1_delivery_reservations')->insert([
                'source' => 'log1-staging', 'delivery_id' => $identifier, 'reservation_id' => $reservation->id,
                'receiving_point' => 'Synthetic Facility', 'intent_digest' => str_repeat('a', 64),
            ]);
        }
        $ids[$status] = $reservation->id;
    }
    echo json_encode($ids, JSON_THROW_ON_ERROR);

    return;
}
if (($argv[1] ?? '') !== 'seed') {
    throw new RuntimeException('Unknown isolated browser fixture action.');
}
$migrationOptions = ['--force' => true, '--no-interaction' => true];
if ($maria !== null) {
    $migrationOptions['--path'] = array_values(array_diff(glob('database/migrations/*.php'), [$timestampPath]));
}
if (Artisan::call('migrate', $migrationOptions) !== 0) {
    throw new RuntimeException('Could not migrate the disposable browser database.');
}

foreach ($fixture['accounts'] as $role => $account) {
    User::factory()->create(['role' => $role === 'other_driver' ? 'driver' : $role, 'status' => 'active', 'email' => $account['email'],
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
    'user_id' => User::where('email', $fixture['accounts']['driver']['email'])->firstOrFail()->id,
    'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => 'SYN-BROWSER', 'license_class' => 'Professional',
    'clutch_authorization' => 'AT', 'license_expiry' => now()->addYear()->toDateString(), 'contact_number' => '09000000000',
    'email' => 'driver@fleet-browser.example.invalid', 'assigned_vehicle_id' => $vehicle->id, 'status' => 'Available',
]);
$driver->licenseCodes()->create(['code' => 'B']);
DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);
if ($maria !== null) {
    $otherDriver = $driver->replicate()->fill([
        'user_id' => User::where('email', $fixture['accounts']['other_driver']['email'])->sole()->id,
        'license_number' => 'SYN-OTHER-BROWSER', 'email' => 'other-driver@fleet-browser.example.invalid', 'assigned_vehicle_id' => null,
    ]);
    $otherDriver->save();
}
$fixtures = [];
foreach (['DISPATCH' => '10:15:00', 'INVALID' => '11:15:00'] as $case => $time) {
    $number = 'SYN-BROWSER-'.$case;
    $origin = 'Synthetic Campus Warehouse';
    $receiving = 'Synthetic Ward Receiving Point';
    $date = now()->addDays(8)->toDateString();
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
if ($supplier) {
    $fixtures['SUPPLIER'] = ['vehicle' => $vehicle->id, 'driver' => $driver->id, 'schedule' => now()->addDays(7)->toDateString()];
}
$fixtures['LOG1'] = ['vehicle' => $vehicle->id, 'driver' => $driver->id, 'schedule' => now()->addDays(5)->toDateString()];

if ($maria !== null) {
    $legacy = $pending->replicate(['log1_delivery_identity'])->fill([
        'reservation_number' => 'SYN-HISTORICAL', 'shipment_id' => '284', 'status' => 'Completed', 'patient_name' => 'Private synthetic fixture',
    ]);
    $legacy->save();
    DB::table('dispatch')->insert([
        'dispatch_number' => 'SYN-HISTORICAL', 'reservation_id' => $legacy->id,
        'dispatch_date' => now()->subYear()->toDateString(), 'departure_time' => '07:00:00', 'trip_status' => 'Completed',
        'created_at' => now()->subYear(), 'updated_at' => now()->subYear(),
    ]);
    $historical = (array) DB::table('dispatch')->where('dispatch_number', 'SYN-HISTORICAL')->sole();
    $options = ['--path' => [$timestampPath], '--force' => true];
    foreach (['VARCHAR(255) NULL', 'TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP'] as $type) {
        DB::statement('ALTER TABLE dispatch ADD started_at '.$type);
        try {
            Artisan::call('migrate', $options);
            throw new LogicException('Retry accepted an incompatible timestamp column.');
        } catch (RuntimeException $exception) {
            if (! str_contains($exception->getMessage(), 'Existing dispatch.started_at is incompatible')
                || Schema::hasColumn('dispatch', 'arrived_at') || DB::table('migrations')->where('migration', $timestampMigration)->exists()) {
                throw $exception;
            }
        }
        Schema::table('dispatch', fn (Blueprint $table) => $table->dropColumn('started_at'));
    }
    Schema::table('dispatch', fn (Blueprint $table) => $table->timestamp('started_at')->nullable());
    if (Artisan::call('migrate', $options) !== 0
        || (array) DB::table('dispatch')->where('id', $historical['id'])->sole() !== $historical + ['started_at' => null, 'arrived_at' => null, 'completed_at' => null]
        || DB::table('migrations')->where('migration', $timestampMigration)->count() !== 1) {
        throw new RuntimeException('The timestamp migration failed to preserve the historical dispatch.');
    }
    $fixtures['DATABASE_VERSION'] = $identity->version;
}

echo json_encode($fixtures, JSON_THROW_ON_ERROR);

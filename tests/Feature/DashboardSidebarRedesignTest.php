<?php

use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\FleetNotification;
use App\Models\FleetSetting;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AuthenticationCodeService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;

it('preserves real dashboard bindings and authorized sidebar navigation for every role', function (string $role) {
    Http::preventStrayRequests();
    $user = User::factory()->create([
        'role' => $role, 'status' => 'active', 'name' => 'Synthetic UI Reviewer',
        'first_name' => 'Synthetic', 'last_name' => 'Reviewer',
        'department' => 'Logistics',
    ]);
    $vehicle = Vehicle::query()->create([
        'plate_number' => 'UI-ONLY-001', 'vehicle_type' => 'Service Vehicle',
        'brand' => 'Synthetic', 'model' => 'UI Vehicle', 'capacity' => 4,
        'fuel_type' => 'Gasoline', 'tank_capacity' => 50, 'current_fuel' => 30,
        'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $driver = Driver::query()->create([
        'user_id' => $role === 'driver' ? $user->id : null,
        'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => 'UI-LICENSE-001',
        'license_class' => 'Professional', 'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09000000000', 'status' => 'Available', 'assigned_vehicle_id' => $vehicle->id,
    ]);
    $reservation = Reservation::query()->create([
        'reservation_number' => 'UI-RSV-001', 'request_type' => 'Administrative Trip',
        'requested_by' => $user->id, 'department' => 'Logistics',
        'pickup_location' => 'Synthetic origin', 'destination' => 'Synthetic destination',
        'schedule_date' => today()->toDateString(), 'schedule_time' => '09:00:00',
        'priority' => 'Normal', 'status' => 'Approved', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);
    Dispatch::query()->create([
        'dispatch_number' => 'UI-DSP-001', 'reservation_id' => $reservation->id,
        'dispatch_date' => today()->toDateString(), 'departure_time' => '09:00:00', 'trip_status' => 'Pending',
    ]);
    Maintenance::query()->create([
        'maintenance_number' => 'UI-MNT-001', 'vehicle_id' => $vehicle->id, 'request_type' => 'Normal',
        'maintenance_type' => 'Preventive Maintenance', 'description' => 'Synthetic UI review',
        'maintenance_date' => today(), 'priority' => 'Normal', 'status' => 'Scheduled', 'cost' => 0,
    ]);
    FleetNotification::query()->create([
        'user_id' => $user->id, 'title' => 'Synthetic vehicle review', 'message' => 'Synthetic UI fixture only',
        'status' => 'unread', 'link' => route('dashboard'),
    ]);
    if (getenv('FLEET_UI_PHASE') === 'before') {
        $directory = getenv('FLEET_UI_EVIDENCE_DIR');
        if (is_string($directory) && is_dir(dirname($directory).'/before/resources/views')) {
            app('view')->getFinder()->prependLocation(dirname($directory).'/before/resources/views');
        }
    }
    $response = $this->actingAs($user)->get(route('dashboard'))->assertSuccessful();
    $html = $response->getContent();
    if (getenv('FLEET_UI_PHASE') === 'before') {
        $response->assertSee('dashboard-v1')->assertSee('sidebar-v1');
    } else {
        $response->assertSee('dashboard-v1')->assertSee('sidebar-v1')
            ->assertSee('aria-label="Main navigation"', false);
        expect(strpos($html, 'id="dashboardReadyVehicles"'))->toBeLessThan(strpos($html, 'id="dashboardFailedPreTripChecks"'));
    }
    $data = $this->getJson(route('dashboard.data'))->assertSuccessful()->json();
    if (getenv('FLEET_UI_PHASE') !== 'before') {
        $response->assertSee('class="app-identity-subtitle" title="Logistics">Logistics</span>', false);
    }
    expect(array_sum(array_column($data['weekly_activity'], 'total')))->toBe(in_array($role, ['finance', 'maintenance'], true) ? 0 : 1);
    foreach ([
        'dashboardReadyVehicles', 'dashboardDriversOnDuty', 'dashboardActiveDispatches',
        'dashboardVehiclesNeedingAttention', 'dashboardEmergencyRequests', 'dashboardWeeklyChart',
        'dashboardWeeklyLegend', 'dashboardFailedPreTripChecks', 'dashboardMaintenanceDue',
        'dashboardDateLabel', 'sidebar', 'sidebarProfileToggle', 'sidebarProfileMenu',
    ] as $id) {
        $response->assertSee('id="'.$id.'"', false);
    }
    foreach ([
        'dashboardReadyVehicles' => 'ready_vehicles', 'dashboardDriversOnDuty' => 'drivers_on_duty',
        'dashboardActiveDispatches' => 'active_dispatches',
    ] as $id => $key) {
        $document = new DOMDocument;
        @$document->loadHTML($html);
        expect(trim($document->getElementById($id)->textContent))->toBe(number_format($data[$key]));
    }
    $response->assertSee(config('fleet_rbac.roles.'.$role))
        ->assertSee('assets/js/dashboard/dashboard.js')->assertSee('assets/js/core/session-security.js')
        ->assertDontSee('SAMPLE DATA')->assertDontSee('RES-1025')->assertDontSee('18 <small>/ 24 fleet', false);
    foreach (['users.view' => 'user-management.index', 'settings.view' => 'settings', 'audit_logs.view' => 'audit-logs.index'] as $permission => $routeName) {
        $link = 'href="'.route($routeName).'"';
        if ($user->hasPermission($permission)) {
            $response->assertSee($link, false);
        } else {
            $response->assertDontSee($link, false);
        }
    }
    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    if (is_string($directory) && is_dir($directory)) {
        $phase = getenv('FLEET_UI_PHASE') ?: 'after';
        file_put_contents($directory.'/'.$phase.'-'.$role.'.html', $html);
        file_put_contents($directory.'/'.$phase.'-'.$role.'.json', json_encode($data, JSON_THROW_ON_ERROR));
        if ($role === 'it_admin') {
            $pending = $reservation->replicate();
            $pending->reservation_number = 'UI-RSV-002';
            $pending->status = 'Pending';
            $pending->save();
            foreach (['vehicles' => 'fleet', 'drivers' => 'driver', 'reservations' => 'reservation.index'] as $module => $routeName) {
                file_put_contents($directory.'/'.$phase.'-module-'.$module.'.html', $this->get(route($routeName))->assertSuccessful()->getContent());
            }
            $dispatcher = User::factory()->create(['role' => 'dispatcher', 'status' => 'active', 'name' => 'Synthetic UI Dispatcher']);
            file_put_contents($directory.'/'.$phase.'-module-reservations-dispatcher.html', $this->actingAs($dispatcher)->get(route('reservation.index'))->assertSuccessful()->getContent());
            $this->actingAs($user);
            $phaseTwoPages = ['dispatch', 'route-planning', 'driver-performance', 'traffic-violations', 'maintenance', 'fuel', 'cost-analysis', 'reports', 'audit-logs', 'user-management', 'settings', 'sanitation', 'profile'];
            foreach ($phaseTwoPages as $module) {
                $page = $this->get('/'.$module)->assertSuccessful();
                if ($phase === 'after') {
                    $page->assertSee('data-fleet-module="'.$module.'"', false);
                }
                file_put_contents($directory.'/'.$phase.'-phase2-'.$module.'.html', $page->getContent());
            }
            $phaseTwoApis = ['/dispatch', '/route-planning', '/driver-performance/data', '/traffic-violations', '/maintenance', '/fuel-records', '/charging-records', '/cost-analysis/data', '/cost-analysis/energy-analytics', '/reports/data', '/settings/data', '/settings/accounts', '/dispatch/available-reservations', '/maintenance/available-vehicles', '/maintenance/next-number', '/fuel-records/next-number', '/route-planning/available-reservations'];
            array_push($phaseTwoApis, '/cost-analysis/budget', '/cost-analysis/budget/history', '/route-planning/stats', '/route-planning/next-number', '/route-planning/map-overview');
            foreach ($phaseTwoApis as $endpoint) {
                $api = $this->getJson($endpoint);
                if ($api->isSuccessful()) {
                    file_put_contents($directory.'/'.$phase.'-p2-api-'.str_replace('/', '_', trim($endpoint, '/')).'.json', $api->getContent());
                }
            }
            foreach (['vehicles' => '/fleet', 'drivers' => '/drivers', 'reservations' => '/reservation', 'vehicle-stats' => '/fleet/stats', 'available-vehicles' => '/fleet/available', 'available-drivers' => '/drivers/available', 'vehicle-detail' => '/fleet/'.$vehicle->id, 'driver-detail' => '/drivers/'.$driver->id, 'reservation-detail' => '/reservation/'.$reservation->id, 'vehicle-capabilities' => '/fleet/capabilities', 'reservation-capabilities' => '/reservation/capabilities', 'next-number' => '/reservation/next-number', 'facilities' => '/reservation/hospital-facilities', 'eligible-assignments' => '/reservation/eligible-assignments'] as $name => $endpoint) {
                if ($name === 'eligible-assignments') {
                    $endpoint .= '?request_type=Administrative%20Trip&schedule_date='.today()->toDateString().'&schedule_time=09:00';
                }
                if (in_array($name, ['next-number', 'facilities', 'available-drivers'], true)) {
                    $this->getJson($endpoint)->assertForbidden();
                    $operator = $name === 'available-drivers'
                        ? User::factory()->create(['role' => 'fleet_manager', 'status' => 'active'])
                        : $dispatcher;
                    $api = $this->actingAs($operator)->getJson($endpoint)->assertSuccessful();
                    $this->actingAs($user);
                } else {
                    $api = $this->getJson($endpoint)->assertSuccessful();
                }
                file_put_contents($directory.'/'.$phase.'-api-'.$name.'.json', $api->getContent());
            }
            file_put_contents($directory.'/'.$phase.'-profile.html', $this->get(route('profile.edit'))->assertSuccessful()->getContent());
            file_put_contents($directory.'/'.$phase.'-routes.html', $this->get(route('route-planning'))->assertSuccessful()->getContent());
            if ($phase === 'after') {
                foreach ([0, 0, 1] as $index => $day) {
                    Dispatch::query()->create([
                        'dispatch_number' => 'UI-CHART-'.$index, 'reservation_id' => $reservation->id,
                        'dispatch_date' => today()->startOfWeek()->addDays($day)->toDateString(),
                        'departure_time' => '09:00:00', 'trip_status' => 'Pending',
                    ]);
                    Maintenance::query()->create([
                        'maintenance_number' => 'UI-LONG-'.$index, 'vehicle_id' => $vehicle->id, 'request_type' => 'Normal',
                        'maintenance_type' => 'Preventive Maintenance',
                        'description' => 'Synthetic maintenance accessibility review with additional explanatory detail',
                        'maintenance_date' => today(), 'priority' => 'High', 'status' => 'Scheduled', 'cost' => 0,
                    ]);
                }
                $mixed = $this->getJson(route('dashboard.data'))->assertSuccessful()->json();
                expect(array_sum(array_column($mixed['weekly_activity'], 'total')))->toBe(4);
                file_put_contents($directory.'/after-chart-mixed.html', $this->get(route('dashboard'))->assertSuccessful()->getContent());
                file_put_contents($directory.'/after-chart-mixed.json', json_encode($mixed, JSON_THROW_ON_ERROR));
            }
        }
    }
    Http::assertNothingSent();
})->with(['it_admin', 'fleet_manager', 'dispatcher', 'driver', 'department_head', 'finance', 'maintenance']);

it('preserves maintenance severity and occurrence order in compact dashboard fixtures', function (string $scenario, int $count) {
    Http::preventStrayRequests();
    $this->freezeTime();
    $user = User::factory()->create(['role' => 'fleet_manager', 'status' => 'active', 'department' => 'Synthetic transport']);
    $organization = $scenario === 'long'
        ? 'Synthetic Regional Hospital and Integrated Specialist Medical Services Organization for Community Transport'
        : 'Synthetic Hospital';
    FleetSetting::query()->create(['settings' => ['general' => [
        'organizationName' => $organization, 'fleetUnitName' => 'Fleet & Transportation Coordination Unit',
    ]]]);
    $vehicle = Vehicle::query()->create([
        'plate_number' => 'UI-V21-001', 'vehicle_type' => 'Service Vehicle',
        'brand' => 'Synthetic', 'model' => $scenario === 'long' ? str_repeat('LongTransportVehicle', 6) : 'Transport',
        'capacity' => 4, 'fuel_type' => 'Gasoline', 'tank_capacity' => 50, 'current_fuel' => 30,
        'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $states = [
        ['In Progress', 'High', 0, 'Critical'], ['Scheduled', 'Normal', 0, 'Critical'],
        ['Scheduled', 'Normal', 2, 'Due soon'], ['In Progress', 'Normal', 4, 'In Progress'],
        ['Scheduled', 'Low', 7, 'Scheduled'],
    ];
    $labels = [];
    foreach (array_slice($states, 0, $count) as $index => [$status, $priority, $days, $label]) {
        $maintenance = Maintenance::query()->create([
            'maintenance_number' => 'UI-V21-MNT-'.$index, 'vehicle_id' => $vehicle->id, 'request_type' => 'Normal',
            'maintenance_type' => $scenario === 'long' ? str_repeat('Comprehensive preventive inspection ', 3).($index + 1) : 'Inspection '.($index + 1),
            'description' => 'Synthetic dashboard fixture only', 'maintenance_date' => today()->addDays($days),
            'status' => $status, 'priority' => $priority, 'cost' => 0,
        ]);
        $labels[$maintenance->id] = $label;
    }
    $phase = getenv('FLEET_UI_PHASE') ?: 'after';
    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    if ($phase === 'before' && is_string($directory)) {
        app('view')->getFinder()->prependLocation(dirname($directory).'/before/resources/views');
    }
    $this->actingAs($user);
    $response = $this->get(route('dashboard'))->assertSuccessful()->assertSee($organization);
    $data = $this->getJson(route('dashboard.data'))->assertSuccessful()->json();
    expect($data['maintenance_alerts'])->toHaveCount($count);
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    $rows = $xpath->query('//*[@id="dashboardMaintenanceList"]//*[@data-maintenance-id]');
    expect($rows->length)->toBe($count);
    foreach ($rows as $index => $row) {
        $record = $data['maintenance_alerts'][$index];
        expect($row->getAttribute('data-maintenance-id'))->toBe((string) $record['id']);
        $badge = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " status-chip ")]', $row)->item(0);
        expect(trim($badge->textContent))->toBe($labels[$record['id']]);
        expect(trim($row->getElementsByTagName('strong')->item(0)->textContent))->toBe($record['maintenance_type']);
    }
    if ($phase !== 'before') {
        $response->assertSee('dashboard-identity-unit')->assertSee('aria-label="Maintenance alerts"', false);
    }
    if ($count === 0) {
        $response->assertSee('No active maintenance alerts.');
    }
    if (is_string($directory) && is_dir($directory)) {
        file_put_contents($directory.'/'.$phase.'-v21-'.$scenario.'.html', $response->getContent());
        file_put_contents($directory.'/'.$phase.'-v21-'.$scenario.'.json', json_encode($data, JSON_THROW_ON_ERROR));
        file_put_contents($directory.'/'.$phase.'-v21-'.$scenario.'-search.json', $this->getJson('/fleet-search?q=vehicle')->assertSuccessful()->getContent());
    }
    Http::assertNothingSent();
})->with([['zero', 0], ['one', 1], ['multiple', 5], ['long', 5]]);

it('keeps maintenance live refresh markup escaped ordered and severity accurate', function () {
    $script = <<<'JS'
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync('public/assets/js/dashboard/dashboard.js','utf8');
const start=source.indexOf('function renderDashboardMaintenanceAlerts('),end=source.indexOf('function renderDashboardRecentActivity(',start);
const list={innerHTML:''};let initialized=0;
const context={document:{getElementById:id=>id==='dashboardMaintenanceList'?list:null},Date,
 escapeDashboardMapHtml:value=>String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('"','&quot;'),
 initDashboardMaintenanceAlerts(){initialized++;}};
vm.createContext(context);vm.runInContext(source.slice(start,end),context);
const date=days=>{const now=new Date();now.setDate(now.getDate()+days);return [now.getFullYear(),String(now.getMonth()+1).padStart(2,'0'),String(now.getDate()).padStart(2,'0')].join('-');};
const records=[['In Progress','High',0],['Scheduled','Normal',0],['Scheduled','Normal',2],['In Progress','Normal',4],['Scheduled','Low',7]]
 .map(([status,priority,days],id)=>({id:id+1,status,priority,maintenance_date:date(days),maintenance_type:'<Unsafe "title">',vehicle:'<Unsafe vehicle>'}));
context.renderDashboardMaintenanceAlerts(records);
assert.equal(initialized,1);assert.equal((list.innerHTML.match(/class="maintenance-heading"/g)||[]).length,5);
assert.deepEqual([...list.innerHTML.matchAll(/data-maintenance-id="(\d+)"/g)].map(match=>Number(match[1])),[1,2,3,4,5]);
assert.deepEqual([...list.innerHTML.matchAll(/class="status-chip [^"]+"\s*>\s*([^<]+)/g)].map(match=>match[1].trim()),['Critical','Critical','Due soon','In Progress','Scheduled']);
assert.ok(list.innerHTML.includes('&lt;Unsafe &quot;title&quot;>'));assert.ok(!list.innerHTML.includes('<Unsafe'));
assert.equal((list.innerHTML.match(/class="maintenance-date"/g)||[]).length,5);
context.renderDashboardMaintenanceAlerts([]);assert.ok(list.innerHTML.includes('No active maintenance alerts.'));
assert.ok(!list.innerHTML.includes('data-maintenance-id'));
context.renderDashboardMaintenanceAlerts(records.slice(0,1));assert.equal(initialized,2);
assert.equal((list.innerHTML.match(/class="maintenance-heading"/g)||[]).length,1);
console.log('Maintenance live markup, labels, order, escaping and empty transitions passed');
JS;
    $process = new Process(['node'], base_path());
    $process->setInput($script)->setTimeout(20)->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    expect($process->getOutput())->toContain('empty transitions passed');
});

it('renders remaining workspaces only through their existing role access rules', function (string $role) {
    Http::preventStrayRequests();
    $user = User::factory()->create(['role' => $role, 'status' => 'active', 'department' => 'Logistics']);
    $this->actingAs($user);
    foreach (['dispatch', 'route-planning', 'driver-performance', 'traffic-violations', 'maintenance', 'fuel', 'cost-analysis', 'reports', 'audit-logs', 'user-management', 'settings', 'sanitation', 'profile'] as $module) {
        $response = $this->get('/'.$module);
        expect($response->getStatusCode())->toBeIn([200, 403]);
        if ($response->isSuccessful()) {
            $response->assertSee('data-fleet-module="'.$module.'"', false);
        }
    }
    Http::assertNothingSent();
})->with(['it_admin', 'fleet_manager', 'dispatcher', 'driver', 'department_head', 'finance', 'maintenance']);

it('displays genuine empty activity and configured organization identity safely', function () {
    Http::preventStrayRequests();
    $user = User::factory()->create(['role' => 'it_admin', 'status' => 'active']);
    FleetSetting::query()->create(['settings' => ['general' => [
        'organizationName' => 'Synthetic Hospital <script>alert(1)</script>',
        'fleetUnitName' => 'Synthetic Fleet Unit',
    ]]]);
    $response = $this->actingAs($user)->get(route('dashboard'))->assertSuccessful();
    $response->assertSee('No fleet activity recorded for this period.')
        ->assertSee('Synthetic Hospital &lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertSee('Synthetic Fleet Unit')->assertDontSee('Tala Hospital')
        ->assertDontSee('<script>alert(1)</script>', false);
    $data = $this->getJson(route('dashboard.data'))->assertSuccessful()->json();
    expect(array_sum(array_column($data['weekly_activity'], 'total')))->toBe(0);
    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    if (is_string($directory) && is_dir($directory)) {
        file_put_contents($directory.'/after-chart-zero.html', $response->getContent());
        file_put_contents($directory.'/after-chart-zero.json', json_encode($data, JSON_THROW_ON_ERROR));
    }
    Http::assertNothingSent();
});

it('uses neutral organization fallbacks for missing or invalid settings', function (mixed $organization) {
    $user = User::factory()->create(['role' => 'it_admin', 'status' => 'active']);
    if ($organization !== null) {
        FleetSetting::query()->create(['settings' => ['general' => ['organizationName' => $organization]]]);
    }
    $this->actingAs($user)->get(route('dashboard'))->assertSuccessful()
        ->assertSee('Not configured')->assertSee('Hospital operations')->assertSee('Fleet &amp; Transportation', false)
        ->assertDontSee('Tala Hospital');
})->with([[null], [''], ['   '], [['unexpected' => 'value']]]);

it('keeps chart rendering truthful during live transitions and escapes tooltip text', function () {
    $script = <<<'JS'
const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const source = fs.readFileSync('public/assets/js/dashboard/dashboard.js', 'utf8');
const start = source.indexOf('function renderDashboardWeeklyActivity(');
const end = source.indexOf('async function applyDashboardLiveData(', start);
const labels = ['max', 'mid'].map(value => ({dataset: {dashboardAxis: value}}));
const shell = {dataset: {}, querySelectorAll: () => labels};
const chart = {closest: () => shell, setAttribute(key, value) {this[key] = value;}};
const legend = {};
const context = {document: {getElementById: id => id === 'dashboardWeeklyChart' ? chart : legend},
    escapeDashboardMapHtml: value => String(value).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('"', '&quot;')};
vm.createContext(context); vm.runInContext(source.slice(start, end), context);
context.renderDashboardWeeklyActivity([{day:'Mon', total:0}], 1);
assert.equal(shell.dataset.empty, 'true');
assert.ok(chart.innerHTML.includes('No fleet activity recorded for this period.'));
assert.ok(!chart.innerHTML.includes('class="bar"'));
context.renderDashboardWeeklyActivity([{day:'Mon',total:2},{day:'<Tue"',total:1},{day:'Wed',total:0}], 2);
assert.equal(shell.dataset.empty, 'false'); assert.equal(labels[0].textContent, 2);
assert.ok(chart.innerHTML.includes('--bar-h: 100%')); assert.ok(chart.innerHTML.includes('--bar-h: 50%'));
assert.ok(chart.innerHTML.includes('--bar-h: 0%')); assert.ok(!chart.innerHTML.includes('--bar-h: 3%'));
assert.ok(chart.innerHTML.includes('&lt;Tue&quot;')); assert.ok(!chart.innerHTML.includes('<Tue"'));
assert.ok(legend.innerHTML.includes('&lt;Tue&quot;'));
context.renderDashboardWeeklyActivity([{day:'Mon',total:3}], 3);
assert.equal(labels[1].textContent, 1.5);
context.renderDashboardWeeklyActivity([], 0);
assert.equal(shell.dataset.empty, 'true'); assert.equal(labels[1].hidden, true);
console.log('Chart live zero/nonzero transitions, exact values and escaped tooltips passed');
JS;
    $process = new Process(['node'], base_path());
    $process->setInput($script)->setTimeout(20)->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    expect($process->getOutput())->toContain('escaped tooltips passed');
});

it('retains Fleet login security and interaction contracts in the reference presentation', function () {
    Http::preventStrayRequests();
    if (getenv('FLEET_UI_PHASE') === 'before') {
        app('view')->getFinder()->prependLocation(dirname(getenv('FLEET_UI_EVIDENCE_DIR')).'/before/resources/views');
    }
    $response = $this->get(route('login'))->assertSuccessful();
    foreach (['loginForm', 'loginEmail', 'loginPassword', 'loginPasswordToggle', 'loginSubmitBtn', 'loginFormError'] as $id) {
        $response->assertSee('id="'.$id.'"', false);
    }
    $response->assertSee('name="_token"', false)->assertSee('name="email"', false)
        ->assertSee('name="password"', false)->assertSee('action="'.route('login').'"', false)
        ->assertSee(route('password.request'), false)->assertSee('assets/js/auth/login.js');
    if (getenv('FLEET_UI_PHASE') !== 'before') {
        $response->assertSee('Staff Sign In')->assertSee('fleet-auth-story')->assertSee('fleet-auth-pulse')
            ->assertDontSee('hospital_bg.png')->assertDontSee('Tala Hospital');
    }
    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    if (is_string($directory) && is_dir($directory)) {
        file_put_contents($directory.'/'.(getenv('FLEET_UI_PHASE') ?: 'after').'-login.html', $response->getContent());
    }
    Http::assertNothingSent();
});

it('keeps successful sign in on the existing two factor navigation path', function () {
    Notification::fake();
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor'))->assertSessionHas('two_factor_user_id', $user->id);
    $this->assertGuest();
    $response = $this->get(route('two-factor'))->assertSuccessful()->assertViewIs('auth.two-factor');
    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    if (is_string($directory) && is_dir($directory)) {
        file_put_contents($directory.'/after-two-factor.html', $response->getContent());
    }
});

it('initializes shell clock and search controls once without backend activity', function () {
    $script = <<<'JS'
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync('public/assets/js/components/navbar.js','utf8');
const start=source.indexOf('function initFleetShellControls('),end=source.indexOf('/* ==========================================\n   Boot Navbar',start);
const events={},buttons={},classes=new Set(),labels={date:{textContent:''},time:{textContent:''}};
let focus=0,timers=0,closed=0;
class Element {closest(){return null;}}
const input={focus(){focus++;}};
const toggle={setAttribute(){},focus(){},addEventListener(event,callback){buttons.toggle=callback;}};
const clock={dataset:{timezone:'Asia/Manila'},querySelector(selector){return selector.includes('-date')?labels.date:labels.time;}};
const navbar={dataset:{},classList:{add:value=>classes.add(value),remove:value=>classes.delete(value),contains:value=>classes.has(value)},querySelector(selector){if(selector.includes('input'))return input;if(selector==='.fleet-search-toggle')return toggle;if(selector==='.fleet-topbar-clock')return clock;return {addEventListener(event,callback){buttons.close=callback;}};}};
const context={Element,Intl,Date,window:{setInterval(callback,delay){assert.equal(delay,1000);timers++;}},document:{addEventListener(event,callback){events[event]=callback;}},closeAllNavbarPanels(){closed++;}};
vm.createContext(context);vm.runInContext(source.slice(start,end),context);
context.initFleetShellControls(navbar);context.initFleetShellControls(navbar);
assert.equal(timers,1);assert.ok(labels.date.textContent);assert.ok(labels.time.textContent);
let prevented=0;
const key={key:'k',target:new Element(),ctrlKey:true,preventDefault(){prevented++;}};
events.keydown(key);assert.equal(focus,1);assert.equal(prevented,1);
key.target.closest=()=>({});events.keydown(key);assert.equal(focus,1,'editable shortcut preserved');
key.target.closest=()=>null;key.isComposing=true;events.keydown(key);assert.equal(focus,1,'IME preserved');
buttons.close();assert.equal(classes.has('fleet-search-open'),false);assert.equal(closed,1);
let panelFocused=0;
const panel={querySelector(){return null;},setAttribute(key,value){assert.equal(key,'tabindex');assert.equal(value,'-1');},focus(){panelFocused++;}};
context.document.getElementById=()=>panel;
const trigger={getAttribute(key){return key==='aria-expanded'?'true':'empty-notifications';}};
events.keydown({key:'ArrowDown',target:{closest:()=>trigger},preventDefault(){}});
assert.equal(panelFocused,1,'empty menu remains keyboard accessible');
console.log('Single local clock, shortcut guards and close behavior passed');
JS;
    $process = new Process(['node'], base_path());
    $process->setInput($script)->setTimeout(20)->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    expect($process->getOutput())->toContain('shortcut guards');
});

it('preserves server expiry and resend rules across the OTP presentation states', function (string $state) {
    $this->freezeTime();
    Notification::fake();
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor'));
    $this->withCookie(config('session.cookie'), session()->getId());
    $service = app(AuthenticationCodeService::class);
    $expiry = $service->activeExpiry($user, AuthenticationCodeService::TYPE_TWO_FACTOR);
    expect($expiry->timestamp - now()->timestamp)->toBe(120);
    if (getenv('FLEET_UI_PHASE') === 'before') {
        app('view')->getFinder()->prependLocation(dirname(getenv('FLEET_UI_EVIDENCE_DIR')).'/before/resources/views');
    }
    if ($state === 'invalid') {
        $this->from(route('two-factor'))->post(route('two-factor.verify'), ['code' => '000000'])
            ->assertRedirect(route('two-factor'))->assertSessionHasErrors('code');
        $this->assertGuest();
    } elseif ($state === 'expired') {
        $this->travel(121)->seconds();
    } elseif ($state === 'cooldown') {
        $this->from(route('two-factor'))->post(route('two-factor.resend'))->assertRedirect(route('two-factor'));
        $this->from(route('two-factor'))->post(route('two-factor.resend'))->assertRedirect(route('two-factor'));
        $this->from(route('two-factor'))->post(route('two-factor.resend'))->assertSessionHasErrors('code');
    }
    $response = $this->get(route('two-factor'))->assertSuccessful()->assertViewIs('auth.two-factor');
    $response->assertSee('name="code"', false)->assertSee('name="_token"', false)
        ->assertSee('action="'.route('two-factor.verify').'"', false)
        ->assertSee('action="'.route('two-factor.resend').'"', false);
    if ($state === 'invalid') {
        $response->assertSee('The verification code is invalid or has expired.');
    }
    if ($state === 'expired') {
        expect($response->viewData('expiresAt'))->toBeNull();
    } else {
        expect($response->viewData('expiresAt')->isFuture())->toBeTrue();
    }
    expect($response->viewData('resendCooldown'))->toBe($state === 'cooldown' ? 30 : 0);
    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    if (is_string($directory) && is_dir($directory)) {
        $phase = getenv('FLEET_UI_PHASE') ?: 'after';
        file_put_contents($directory.'/'.$phase.'-otp-'.$state.'.html', $response->getContent());
        file_put_contents($directory.'/'.$phase.'-otp-'.$state.'.json', json_encode([
            'server_now_ms' => now()->timestamp * 1000,
            'expires_at_ms' => $response->viewData('expiresAt')?->timestamp * 1000,
            'resend_cooldown' => $response->viewData('resendCooldown'),
        ], JSON_THROW_ON_ERROR));
    }
    if ($state === 'valid') {
        $this->travel(45)->seconds();
        $this->get(route('two-factor'))->assertSuccessful()->assertViewHas('expiresAt', fn ($value) => $value->timestamp === $expiry->timestamp);
        expect($expiry->timestamp - now()->timestamp)->toBe(75);
    }
})->with(['valid', 'invalid', 'expired', 'cooldown']);

it('preserves operational module visibility and permitted creation controls for every role', function (string $role) {
    Http::preventStrayRequests();
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);
    $this->actingAs($user);
    foreach (['vehicles' => ['fleet', 'addVehicleBtn', 'vehicleSearch'], 'drivers' => ['driver', 'addDriverBtn', 'driverSearch'], 'reservations' => ['reservation.index', 'addReservationBtn', 'reservationSearch']] as $module => [$routeName, $createId, $searchId]) {
        $response = $this->get(route($routeName));
        if (! $user->canViewModule($module)) {
            $response->assertForbidden();

            continue;
        }
        $response->assertSuccessful()->assertSee('data-fleet-module="'.$module.'"', false)
            ->assertSee('id="'.$searchId.'"', false);
        if ($user->hasPermission($module.'.create')) {
            $response->assertSee('id="'.$createId.'"', false);
        } else {
            $response->assertDontSee('id="'.$createId.'"', false);
        }
    }
    Http::assertNothingSent();
})->with(['it_admin', 'fleet_manager', 'dispatcher', 'driver', 'department_head', 'finance', 'maintenance']);

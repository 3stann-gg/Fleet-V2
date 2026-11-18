<?php

use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Notifications\AccountCreatedNotification;
use App\Notifications\AccountUpdatedNotification;
use App\Policies\AuditLogPolicy;
use App\Policies\CostBudgetPolicy;
use App\Policies\DispatchPolicy;
use App\Policies\RoutePlanPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;

function hierarchyUser(string $role): User
{
    return User::factory()->create([
        'first_name' => 'Synthetic', 'last_name' => 'Hierarchy',
        'name' => 'Synthetic Hierarchy', 'role' => $role, 'status' => 'active',
    ]);
}

/** @return array<string, mixed> */
function hierarchyAccountPayload(User $user, array $overrides = []): array
{
    return array_replace($user->only(['first_name', 'last_name', 'email', 'role', 'status']), $overrides);
}

/** @return array<string, string> */
function hierarchyAccountState(): array
{
    return collect(['users', 'audit_logs', 'fleet_settings'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()])
        ->all();
}

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    Http::fake();
});

it('keeps canonical role keys and uses the approved hierarchy labels', function () {
    expect(array_keys(config('fleet_rbac.roles')))->toBe([
        'it_admin', 'fleet_manager', 'dispatcher', 'driver', 'department_head', 'finance', 'maintenance',
    ])->and(config('fleet_rbac.roles.it_admin'))->toBe('IT Admin (Super Admin)')
        ->and(config('fleet_rbac.roles.fleet_manager'))->toBe('Fleet Manager (Admin)');
});

it('grants IT Admin account management and operational reads without bypassing integrity policies', function () {
    $admin = hierarchyUser('it_admin');
    foreach (['users.create', 'users.update', 'users.assign_role', 'settings.view', 'routes.view',
        'vehicles.view', 'hospital_facilities.view'] as $permission) {
        expect(Gate::forUser($admin)->allows($permission))->toBeTrue();
    }
    foreach (['settings.update', 'routes.manage', 'vehicles.update', 'driver_qualifications.update', 'hospital_facilities.manage', 'reports.export'] as $permission) {
        expect(Gate::forUser($admin)->allows($permission))->toBeFalse();
    }
    Gate::define('hierarchy.denied', fn (User $user): bool => false);
    expect(Gate::forUser($admin)->allows('hierarchy.denied'))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('unknown.permission'))->toBeFalse()
        ->and(app(RoutePlanPolicy::class)->delete($admin, new RoutePlan))->toBeFalse()
        ->and(app(AuditLogPolicy::class)->update($admin, new AuditLog))->toBeFalse()
        ->and(app(AuditLogPolicy::class)->delete($admin, new AuditLog))->toBeFalse()
        ->and(app(DispatchPolicy::class)->accept($admin, new Dispatch))->toBeFalse()
        ->and(app(DispatchPolicy::class)->completePreTrip($admin, new Dispatch))->toBeFalse();
    $this->actingAs($admin)->postJson(route('tracking.location.store'), [])->assertForbidden();
    Http::assertNothingSent();
});

it('retains role specific budget and reassignment authority', function (string $role, bool $budget, bool $review) {
    $user = hierarchyUser($role);
    $policy = app(DispatchPolicy::class);
    expect(app(CostBudgetPolicy::class)->manage($user))->toBe($budget)
        ->and($policy->reviewReassignmentList($user))->toBe($review)
        ->and($policy->reviewReassignment($user, new Dispatch))->toBe($review)
        ->and($policy->approveReassignment($user, new Dispatch))->toBe($review)
        ->and($policy->rejectReassignment($user, new Dispatch))->toBe($review);
})->with([
    ['it_admin', false, false], ['fleet_manager', false, false], ['dispatcher', false, true],
    ['finance', true, false], ['driver', false, false], ['maintenance', false, false], ['department_head', false, false],
]);

it('preserves each roles operational module boundaries', function (string $role, array $denied) {
    $this->actingAs(hierarchyUser($role));
    foreach ([
        'vehicles' => 'fleet', 'drivers' => 'drivers', 'reservations' => 'reservation.index',
        'dispatch' => 'dispatch', 'maintenance' => 'maintenance', 'fuel' => 'fuel',
        'route_planning' => 'route-planning', 'cost_analysis' => 'cost-analysis',
        'reports' => 'reports', 'audit_logs' => 'audit-logs.index',
    ] as $module => $routeName) {
        $response = $this->get(route($routeName));
        if (in_array($module, $denied, true)) {
            $response->assertForbidden();
        } else {
            $this->assertTrue($response->isSuccessful(), $role.' -> '.$routeName.' returned '.$response->status());
        }
    }
    Http::assertNothingSent();
})->with([
    ['it_admin', []], ['fleet_manager', []], ['dispatcher', ['maintenance', 'cost_analysis', 'audit_logs']],
    ['driver', ['maintenance', 'cost_analysis', 'reports', 'audit_logs']],
    ['department_head', ['vehicles', 'drivers', 'maintenance', 'fuel', 'route_planning', 'cost_analysis', 'reports', 'audit_logs']],
    ['finance', ['drivers', 'reservations', 'dispatch', 'route_planning', 'audit_logs']],
    ['maintenance', ['drivers', 'reservations', 'dispatch', 'route_planning', 'audit_logs']],
]);

it('lets IT Admin inspect archived reservations without leaking them into active listings', function () {
    $admin = hierarchyUser('it_admin');
    $archived = Reservation::query()->create([
        'reservation_number' => 'SYNTHETIC-RBAC-ARCHIVED', 'request_type' => 'Administrative Trip',
        'pickup_location' => 'Synthetic origin', 'destination' => 'Synthetic destination',
        'schedule_date' => now()->addDay()->toDateString(), 'schedule_time' => '09:00:00',
        'priority' => 'Normal', 'status' => 'Pending', 'archived_at' => now(), 'archived_by' => $admin->id,
    ]);
    $this->actingAs($admin)->getJson(route('reservation.index', ['show_archived' => true]))
        ->assertSuccessful()->assertJsonPath('reservations.0.id', $archived->id);
    $this->getJson(route('reservation.index'))->assertSuccessful()->assertJsonCount(0, 'reservations');
});

it('renders role labels and only shows administration links to IT Admin', function (string $role) {
    $user = hierarchyUser($role);
    $response = $this->actingAs($user)->get(route('dashboard'))->assertSuccessful()
        ->assertSee(config('fleet_rbac.roles.'.$role));
    $link = 'href="'.route('user-management.index').'"';
    if ($role === 'it_admin') {
        $response->assertSee($link, false);
        $this->get(route('user-management.index'))->assertSuccessful();
        $this->get(route('settings'))->assertSuccessful();
    } else {
        $response->assertDontSee($link, false);
        $this->get(route('user-management.index'))->assertForbidden();
        $settings = $this->get(route('settings'));
        $role === 'fleet_manager' ? $settings->assertSuccessful() : $settings->assertForbidden();
    }
    $profile = $this->get(route('profile.edit'))->assertSuccessful()->assertSee(config('fleet_rbac.roles.'.$role));
    $profile->assertViewHas('profilePermissions', fn (array $permissions): bool => $permissions['canAccessSettings'] === in_array($role, ['it_admin', 'fleet_manager'], true));
    if (in_array($role, ['it_admin', 'fleet_manager'], true)) {
        foreach ([new AccountCreatedNotification('synthetic-test-only'), new AccountUpdatedNotification] as $notification) {
            $mail = $notification->toMail($user);
            expect(view($mail->view, $mail->viewData)->render())->toContain(config('fleet_rbac.roles.'.$role));
        }
    }
})->with(['it_admin', 'fleet_manager', 'dispatcher', 'driver', 'department_head', 'finance', 'maintenance']);

it('denies non IT account administration and protected settings without side effects', function (string $role, string $operation) {
    $actor = hierarchyUser($role);
    $target = hierarchyUser('finance');
    $before = hierarchyAccountState();
    $this->actingAs($actor);
    $response = match ($operation) {
        'create' => $this->postJson(route('settings.accounts.store'), [
            ...hierarchyAccountPayload($target), 'email' => 'new-privileged@example.invalid',
            'role' => 'it_admin', 'password' => 'synthetic-password', 'password_confirmation' => 'synthetic-password',
        ]),
        'assign_other' => $this->patchJson(route('settings.accounts.update', $target), hierarchyAccountPayload($target, ['role' => 'it_admin'])),
        'self_escalate' => $this->patchJson(route('settings.accounts.update', $actor), hierarchyAccountPayload($actor, ['role' => 'it_admin'])),
        'reset_password' => $this->postJson(route('settings.accounts.reset-password', $target), [
            'password' => 'synthetic-password', 'password_confirmation' => 'synthetic-password',
        ]),
        'deactivate' => $this->deleteJson(route('settings.accounts.destroy', $target)),
        'settings' => $this->putJson(route('settings.update'), ['settings' => ['vehicles' => ['requirePlateNumber' => false]]]),
        'settings_reset' => $this->postJson(route('settings.reset')),
        'directory' => $this->getJson(route('settings.accounts.index')),
    };
    $response->assertForbidden();
    expect(hierarchyAccountState())->toBe($before);
    Http::assertNothingSent();
    Notification::assertNothingSent();
})->with(['fleet_manager', 'dispatcher', 'driver', 'department_head', 'finance', 'maintenance'])
    ->with(['create', 'assign_other', 'self_escalate', 'reset_password', 'deactivate', 'settings', 'settings_reset', 'directory']);

it('allows only explicit privileged role creation and preserves the existing Fleet Manager account', function (string $role) {
    $admin = hierarchyUser('it_admin');
    $fleetManager = User::factory()->create(['role' => 'fleet_manager', 'email' => 'himsfleet@gmail.com']);
    $before = $fleetManager->fresh()->getRawOriginal();
    $this->actingAs($admin)->postJson(route('settings.accounts.store'), [
        'first_name' => 'Synthetic', 'last_name' => 'New Account', 'email' => 'new-account@example.invalid',
        'role' => $role, 'password' => 'synthetic-password', 'password_confirmation' => 'synthetic-password',
    ])->assertCreated()->assertJsonPath('user.role', $role);
    expect($fleetManager->fresh()->getRawOriginal())->toBe($before);
    $audit = AuditLog::query()->sole();
    expect($audit->user_id)->toBe($admin->id)
        ->and($audit->action)->toBe('Created')->and($audit->new_values['role'])->toBe($role);
})->with(['it_admin', 'fleet_manager']);

it('audits privileged role assignments with stable old and new keys', function (string $role) {
    $admin = hierarchyUser('it_admin');
    $target = hierarchyUser('finance');
    $this->actingAs($admin)->patchJson(route('settings.accounts.update', $target), hierarchyAccountPayload($target, ['role' => $role]))
        ->assertSuccessful();
    $audit = AuditLog::query()->sole();
    expect($target->fresh()->role)->toBe($role)
        ->and($audit->user_id)->toBe($admin->id)
        ->and($audit->old_values['role'])->toBe('finance')->and($audit->new_values['role'])->toBe($role);
})->with(['it_admin', 'fleet_manager']);

it('protects the sole Super Admin against self role status and deactivation changes', function (string $operation) {
    $admin = hierarchyUser('it_admin');
    $before = hierarchyAccountState();
    $this->actingAs($admin);
    $response = $operation === 'deactivate'
        ? $this->deleteJson(route('settings.accounts.destroy', $admin))
        : $this->patchJson(route('settings.accounts.update', $admin), hierarchyAccountPayload($admin, [
            $operation => $operation === 'role' ? 'fleet_manager' : 'inactive',
        ]));
    $response->assertUnprocessable();
    expect(hierarchyAccountState())->toBe($before)
        ->and(User::where('role', 'it_admin')->where('status', 'active')->count())->toBe(1);
})->with(['role', 'status', 'deactivate']);

it('does not let IT Admin bypass self protection through profile deletion', function (bool $anotherAdmin) {
    $admin = hierarchyUser('it_admin');
    if ($anotherAdmin) {
        hierarchyUser('it_admin');
    }
    $before = hierarchyAccountState();
    $this->actingAs($admin)->deleteJson(route('profile.destroy'), ['password' => 'password'])->assertForbidden();
    expect(hierarchyAccountState())->toBe($before);
    $this->assertAuthenticatedAs($admin);
})->with(['sole Super Admin' => false, 'multiple Super Admins' => true]);

it('denies newly restricted operational endpoints before domain validation', function (string $routeName) {
    $admin = hierarchyUser('it_admin');
    $this->actingAs($admin)->postJson(route($routeName), [])->assertForbidden();
    Http::assertNothingSent();
})->with(['vehicles.store', 'drivers.store', 'maintenance.store', 'fuel.store']);

it('uses approved role labels and exposes full vehicle fields to both operational administrators in JavaScript', function () {
    $script = <<<'JS'
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const context=vm.createContext({window:{},document:{addEventListener(){},getElementById(){return null;},querySelectorAll(){return[];}}});
vm.runInContext(fs.readFileSync(process.argv[1]+'/user-management/account-management.js','utf8'),context);
assert.equal(context.getAccountRoleLabel('it_admin'),'IT Admin (Super Admin)');
assert.equal(context.getAccountRoleLabel('fleet_manager'),'Fleet Manager (Admin)');
assert.match(context.buildAccountRoleOptions('it_admin'),/IT Admin \(Super Admin\)/);
assert.match(context.buildAccountRoleOptions('fleet_manager'),/Fleet Manager \(Admin\)/);
assert.doesNotMatch(context.buildAccountRoleOptions('it_admin'),/value="super_admin"/);
vm.runInContext(fs.readFileSync(process.argv[1]+'/vehicle/vehicle-edit.js','utf8'),context);
const fields=new Map(),field=id=>fields.get(id)||fields.set(id,{disabled:false,closest:()=>({hidden:false})}).get(id);
context.document.getElementById=field;
for(const role of ['fleet_manager','it_admin']) {
 context.window.FleetRBAC={getRole:()=>role,hasPermission:()=>true};
 context.applyVehicleEditRbac();
 assert.equal(field('editVehiclePlate').disabled,false);
 assert.equal(field('editVehicleCapacity').disabled,false);
}
context.window.FleetRBAC={getRole:()=>'maintenance',hasPermission:()=>true};
context.applyVehicleEditRbac();
assert.equal(field('editVehiclePlate').disabled,true);
assert.equal(field('editVehicleBatteryHealth').disabled,false);
console.log('PASS');
JS;
    $process = new Process(['node', '-e', $script, public_path('assets/js')]);
    $process->setTimeout(20)->mustRun();
    expect(trim($process->getOutput()))->toBe('PASS');
});

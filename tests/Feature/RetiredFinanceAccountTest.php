<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Policies\FinanceExpensePolicy;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

it('retires legacy Finance in place and rejects its future assignment', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'it_admin']);
    $legacy = User::factory()->create(['role' => 'finance', 'status' => 'active']);
    $other = User::factory()->create(['role' => 'dispatcher']);
    $audit = AuditLog::query()->create(['user_id' => $legacy->id, 'user_role' => 'finance',
        'module' => 'Synthetic history', 'action' => 'Recorded', 'description' => 'Historical actor retained']);

    $account = ['first_name' => 'Synthetic', 'last_name' => 'Account', 'email' => 'retire-fixture@example.test',
        'role' => 'finance', 'password' => 'SyntheticPassword1!', 'password_confirmation' => 'SyntheticPassword1!'];
    $this->actingAs($admin)->postJson(route('settings.accounts.store'), $account)
        ->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->patchJson(route('settings.accounts.update', $other), [...$account, 'email' => $other->email])
        ->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->patchJson(route('settings.accounts.update', $legacy), [...$account, 'email' => $legacy->email, 'role' => 'fleet_manager'])
        ->assertForbidden();
    $this->postJson(route('settings.accounts.reset-password', $legacy), $account)->assertForbidden();
    $this->getJson(route('settings.accounts.show', $legacy))->assertOk();
    $this->deleteJson(route('settings.accounts.destroy', $legacy))->assertSuccessful();
    $this->patchJson(route('settings.accounts.update', $legacy), ['status' => 'active'])->assertForbidden();

    expect($legacy->fresh()->role)->toBe('finance')->and($legacy->fresh()->status)->toBe('inactive')
        ->and($audit->fresh()->user_id)->toBe($legacy->id)->and($audit->fresh()->user_role)->toBe('finance');
    $this->assertDatabaseHas('audit_logs', ['module' => 'Account Management', 'action' => 'Deactivated', 'auditable_id' => $legacy->id]);
    Notification::assertNothingSent();
});

it('rejects legacy Finance sessions even on web routes without Fleet session middleware', function (string $method, string $route) {
    $legacy = User::factory()->create(['role' => 'finance', 'status' => 'active']);
    $this->actingAs($legacy)->json($method, route($route))->assertForbidden()->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    $this->assertGuest();
})->with([['GET', 'settings.data'], ['POST', 'session.activity'], ['GET', 'password.confirm'], ['GET', 'cost-analysis']]);

it('blocks a retired account before login, pending 2FA and password recovery', function () {
    Notification::fake();
    $legacy = User::factory()->create(['role' => 'finance', 'status' => 'active']);
    $this->post('/login', ['email' => $legacy->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->withSession(['two_factor_user_id' => $legacy->id])->get(route('two-factor'))->assertRedirect(route('login'));
    $this->post(route('password.email'), ['email' => $legacy->email])->assertRedirect(route('password.verify'));
    $this->withSession(['password_recovery_user_id' => $legacy->id, 'password_recovery_verified_at' => now()->timestamp])
        ->put(route('password.recovery.update'), ['password' => 'ChangedPassword123!', 'password_confirmation' => 'ChangedPassword123!'])
        ->assertRedirect(route('password.request'));
    expect(Hash::check('password', $legacy->fresh()->password))->toBeTrue();
    $this->assertGuest();
    Notification::assertNothingSent();
});

it('does not honor stale expense pilot permissions for a retired account', function () {
    $legacy = User::factory()->create(['role' => 'finance', 'status' => 'active']);
    $abilities = ['prepare', 'validate', 'submit', 'request_change', 'view_status', 'synchronize'];
    config([
        'finance_expenses.preparation_enabled' => true, 'finance_expenses.write_enabled' => true,
        'finance_expenses.status_read_enabled' => true,
        'finance_expenses.pilot_permissions' => [$legacy->id => array_map(fn (string $ability): string => 'finance_expenses.'.$ability, $abilities)],
    ]);

    foreach ($abilities as $ability) {
        expect(app(FinanceExpensePolicy::class)->assigned($legacy, $ability))->toBeFalse();
    }
});

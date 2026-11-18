<?php

use App\Models\User;
use App\Services\AuthenticationCodeService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\Process\Process;

it('releases the resend button at the deadline and permits only one submission', function (int $cooldown) {
    $html = view('auth.two-factor', [
        'expiresAt' => now()->addMinutes(2), 'resendCooldown' => $cooldown,
        'errors' => new ViewErrorBag,
    ])->render();
    $script = <<<'JS'
const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const {html, cooldown} = JSON.parse(fs.readFileSync(0, 'utf8'));
const code = [...html.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
let now = 100000, nextId = 0, ready;
const timers = new Map(), listeners = {};
const form = {dataset: {}, addEventListener: (type, callback) => listeners[type] = callback};
const button = {disabled: false}, text = {textContent: ''};
const elements = {twoFactorResendForm: form, twoFactorResendBtn: button, twoFactorResendText: text};
const context = vm.createContext({
 document: {getElementById: id => elements[id] || null, addEventListener: (type, callback) => ready = callback},
 Date: {now: () => now}, setInterval: callback => {timers.set(++nextId, callback); return nextId;},
 clearInterval: id => timers.delete(id)
});
vm.runInContext(code, context); ready();
assert.equal(button.disabled, cooldown > 0);
assert.equal(timers.size, cooldown > 0 ? 1 : 0);
ready(); assert.equal(timers.size, cooldown > 0 ? 1 : 0, 'no duplicate resend interval');
const submit = () => {let prevented = false; listeners.submit({preventDefault: () => prevented = true}); return prevented;};
if (cooldown > 0) {
 assert.equal(submit(), true, 'early programmatic submit blocked');
 now += (cooldown * 1000) - 1;
 for (const callback of [...timers.values()]) callback();
 assert.equal(button.disabled, true); assert.equal(text.textContent, 'Resend available in 1s');
 now += 1;
 for (const callback of [...timers.values()]) callback();
}
assert.equal(button.disabled, false); assert.equal(text.textContent, 'Resend Code');
assert.equal(timers.size, 0); assert.equal(submit(), false);
assert.equal(button.disabled, true); assert.equal(text.textContent, 'Sending…');
assert.equal(submit(), true, 'duplicate resend blocked');
assert.equal(text.textContent.includes('-'), false);
console.log('resend deadline and duplicate-submit assertions passed');
JS;
    $process = new Process(['node', '-e', $script], base_path());
    $process->setInput(json_encode(['html' => $html, 'cooldown' => $cooldown], JSON_THROW_ON_ERROR));
    $process->mustRun();
    expect($process->getOutput())->toContain('assertions passed');
})->with([0, 1, 2, 30, 120]);

it('preserves server cooldown and original OTP expiry across page refreshes', function (int $remaining) {
    $this->freezeTime();
    Notification::fake();
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor'));
    $this->withCookie(config('session.cookie'), session()->getId());
    $service = app(AuthenticationCodeService::class);
    $expiry = $service->activeExpiry($user, AuthenticationCodeService::TYPE_TWO_FACTOR)->timestamp;
    session()->put('auth_resend.two_factor.attempts', AuthenticationCodeService::RESEND_MAX_ATTEMPTS);
    session()->put('auth_resend.two_factor.cooldown_until', now()->timestamp + $remaining);
    foreach (range(1, 2) as $refresh) {
        $this->get(route('two-factor'))->assertSuccessful()
            ->assertViewHas('resendCooldown', $remaining)
            ->assertViewHas('expiresAt', fn ($value) => $value->timestamp === $expiry)
            ->assertSee('name="code"', false)->assertSee('name="_token"', false);
    }
    if ($remaining > 0) {
        $this->from(route('two-factor'))->post(route('two-factor.resend'))->assertRedirect(route('two-factor'))->assertSessionHasErrors('code');
        expect($service->activeExpiry($user, AuthenticationCodeService::TYPE_TWO_FACTOR)->timestamp)->toBe($expiry);
    }
    $this->travel($remaining)->seconds();
    $this->get(route('two-factor'))->assertSuccessful()->assertViewHas('resendCooldown', 0);
})->with([0, 1, 2, 30]);

it('animates runtime theme changes only and preserves persistence system preference and reduced motion', function () {
    $script = <<<'JS'
const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const source = fs.readFileSync('public/assets/js/core/main.js', 'utf8');
const code = source.slice(source.indexOf('const HIMS_FLEET_THEME_KEY'), source.indexOf('function initSidebarProfileDropdown'));
let theme = 'dark', preference = 'dark', reduced = false, system = 'light', nextId = 0, systemListener;
const classes = new Set(), timers = new Map();
const root = {getAttribute: () => theme, setAttribute: (key, value) => theme = value,
 classList: {toggle: (name, enabled) => enabled ? classes.add(name) : classes.delete(name), remove: name => classes.delete(name)}, offsetWidth: 1280};
const context = vm.createContext({
 document: {documentElement: root, body: {}, getElementById: () => null, querySelectorAll: () => []},
 localStorage: {getItem: () => preference, setItem: (key, value) => preference = value},
 window: {matchMedia: query => ({matches: query.includes('reduced') ? reduced : system === 'dark', addEventListener: (event, callback) => systemListener = callback})},
 setTimeout: callback => {timers.set(++nextId, callback); return nextId;}, clearTimeout: id => timers.delete(id)
});
vm.runInContext(code, context);
assert.equal(theme, 'dark'); assert.equal(classes.size, 0); assert.equal(timers.size, 0, 'first paint has no animation');
context.applyTheme('light'); assert.equal(theme, 'light'); assert.equal(preference, 'light'); assert.equal(classes.size, 1);
context.applyTheme('dark'); context.applyTheme('light'); assert.equal(timers.size, 1, 'rapid toggles replace timer');
for (const callback of [...timers.values()]) callback(); timers.clear(); assert.equal(classes.size, 0);
context.applyTheme('system'); assert.equal(preference, 'system');
context.initSystemThemeListener(); system = 'dark'; systemListener();
assert.equal(theme, 'dark'); assert.equal(preference, 'system'); assert.equal(classes.size, 1);
reduced = true; context.applyTheme('light'); assert.equal(classes.size, 0); assert.equal(timers.size, 0);
root.getAttribute = () => null; context.applyTheme('dark'); assert.equal(classes.size, 0, 'no initial attribute means no animation');
console.log('theme lifecycle assertions passed');
JS;
    $process = new Process(['node', '-e', $script], base_path());
    $process->mustRun();
    expect($process->getOutput())->toContain('theme lifecycle assertions passed');
});

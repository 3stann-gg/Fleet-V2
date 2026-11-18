<?php

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function sessionSecurityLoginCode(User $user): string
{
    Notification::fake();
    test()->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor'));
    test()->assertGuest();
    $code = '';
    Notification::assertSentTo($user, TwoFactorCodeNotification::class, function ($notification) use ($user, &$code): bool {
        $code = $notification->toMail($user)->viewData['code'];

        return true;
    });

    return $code;
}

test('completed two factor login initializes a non-secret generation and survives first module navigation', function () {
    $this->freezeTime();
    $user = User::factory()->create(['role' => 'fleet_manager']);
    $code = sessionSecurityLoginCode($user);
    expect(session('fleet_login_id'))->toBeNull();
    $this->post('/two-factor', ['code' => $code])
        ->assertRedirect(route('dashboard', absolute: false))
        ->assertSessionHas('last_user_activity', now()->timestamp)
        ->assertSessionMissing('two_factor_user_id');
    $this->assertAuthenticatedAs($user);
    $loginId = session('fleet_login_id');
    expect(Str::isUuid($loginId))->toBeTrue()
        ->and($loginId)->not->toBe(session()->getId());
    $this->get('/dashboard')->assertSuccessful()
        ->assertSee('name="fleet-login-id" content="'.$loginId.'"', false);
    $this->get('/route-planning')->assertSuccessful()->assertSessionHas('fleet_login_id', $loginId);
    $this->postJson('/session/activity')->assertSuccessful();
    $this->get('/dashboard')->assertSuccessful();
    $this->assertAuthenticatedAs($user);
});

test('relogin gets a fresh generation and explicit logout invalidates the previous session', function () {
    $user = User::factory()->create(['role' => 'fleet_manager']);
    $code = sessionSecurityLoginCode($user);
    $this->post('/two-factor', ['code' => $code])->assertRedirect();
    $first = session('fleet_login_id');
    $this->post('/logout')->assertRedirect('/')->assertSessionMissing('fleet_login_id');
    $this->assertGuest();
    $this->get('/dashboard')->assertRedirect(route('login'));
    $code = sessionSecurityLoginCode($user);
    $this->post('/two-factor', ['code' => $code])->assertRedirect();
    expect(session('fleet_login_id'))->not->toBe($first);
    $this->assertAuthenticatedAs($user);
});

test('invalid or expired two factor codes never establish a login generation', function (bool $expired) {
    $user = User::factory()->create(['role' => 'fleet_manager']);
    $code = sessionSecurityLoginCode($user);
    if ($expired) {
        $this->travel(121)->seconds();
    } else {
        $code = $code === '100000' ? '100001' : '100000';
    }
    $this->post('/two-factor', ['code' => $code])->assertSessionHasErrors('code')
        ->assertSessionMissing('fleet_login_id');
    $this->assertGuest();
    $this->get('/dashboard')->assertRedirect(route('login'));
})->with(['invalid' => false, 'expired' => true]);

test('missing pending two factor session requires login', function () {
    $this->post('/two-factor', ['code' => '123456'])->assertRedirect(route('login'))
        ->assertSessionMissing('fleet_login_id');
    $this->assertGuest();
});

test('five minute server idle boundary remains enforced', function (int $seconds, bool $expired) {
    $user = User::factory()->create(['role' => 'fleet_manager']);
    $response = $this->actingAs($user)
        ->withSession(['last_user_activity' => now()->timestamp - $seconds, 'fleet_login_id' => (string) Str::uuid()])
        ->getJson(route('settings.data'));
    if ($expired) {
        $response->assertUnauthorized()->assertJsonPath('code', 'SESSION_IDLE_TIMEOUT')
            ->assertSessionMissing('fleet_login_id');
        $this->assertGuest();
    } else {
        $response->assertSuccessful();
        $this->assertAuthenticatedAs($user);
    }
})->with(['before boundary' => [299, false], 'at boundary' => [300, true]]);

test('unauthenticated activity cannot establish an authenticated session', function () {
    $this->postJson('/session/activity')->assertUnauthorized();
    $this->assertGuest();
});

test('browser session lifecycle protects navigation logout and idle behavior', function (string $scenario) {
    $script = <<<'JS'
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(process.argv[1], 'utf8'), scenario = process.argv[2];
const STATE='himsFleetSessionState', TABS='himsFleetOpenTabs';
let now=1000000;
const shared=new Map();
const flush=async()=>{for(let i=0;i<5;i++) await new Promise(resolve=>setImmediate(resolve));};
const state=()=>JSON.parse(shared.get(STATE)||'null');
function page({id='one',login='auth-one',hold=false,fail=false,storage=new Map()}={}) {
 storage.set('himsFleetTabId',id);
 const listeners={},timers=[],requests=[],redirects=[];
 let release;
 const pending=new Promise(resolve=>release=resolve);
 const context=vm.createContext({
  Date:class extends Date {static now(){return now;}},
  Math,JSON,Number,Object,String,Promise,
  localStorage:{getItem:key=>shared.get(key)??null,setItem:(key,value)=>shared.set(key,value),removeItem:key=>shared.delete(key)},
  sessionStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value)},
  document:{readyState:'complete',querySelector:selector=>({getAttribute:()=>selector.includes('fleet-login-id')?login:'test-csrf'})},
  window:{addEventListener:(key,fn)=>(listeners[key]??=[]).push(fn),location:{replace:value=>redirects.push(value)}},
  setInterval:(fn,ms)=>{timers.push({fn,ms});return timers.length;},
  requestAnimationFrame:fn=>fn(),
  fetch:(url,options)=>{
   requests.push({url,...options});
   if(url==='/session/activity'&&fail) return Promise.reject(Error('synthetic network failure'));
   if(url==='/session/activity'&&hold) return pending;
   return Promise.resolve({ok:true,status:200});
  }
 });
 vm.runInContext(source,context);
 return {context,listeners,timers,requests,redirects,storage,release,
  fire:(event,data={})=>(listeners[event]||[]).forEach(fn=>fn(data)),
  tick:ms=>timers.filter(timer=>timer.ms===ms).forEach(timer=>timer.fn()),
  logouts:()=>requests.filter(request=>request.url==='/logout')};
}
(async()=>{
 if(scenario==='delayed activity navigation'){
  const first=page({hold:true});await flush();
  assert.equal(first.requests[0].url,'/session/activity');
  assert.equal(first.listeners.pagehide.length,1);assert.equal(first.listeners.storage.length,1);
  first.fire('pagehide');const next=page({storage:first.storage});await flush();
  assert.equal(next.logouts().length,0);assert.equal(state().active,true);
  first.release({ok:true,status:200});await flush();
 }else if(scenario==='normal navigation and reload'){
  let current=page();await flush();
  for(let i=0;i<3;i++){current.fire('pagehide');current=page({storage:current.storage});await flush();assert.equal(current.logouts().length,0);}
 }else if(scenario==='fresh login replaces stale active storage'){
  shared.set(STATE,JSON.stringify({active:true,loginId:'older-auth',lastActivityAt:now-400000}));
  const current=page();await flush();
  assert.equal(current.logouts().length,0);assert.equal(state().loginId,'auth-one');assert.equal(state().lastActivityAt,now);
 }else if(scenario==='fresh login replaces logged out storage'){
  shared.set(STATE,JSON.stringify({active:false,loginId:'older-auth'}));
  const current=page();await flush();assert.equal(current.logouts().length,0);assert.equal(state().active,true);
 }else if(scenario==='legacy session navigation'){
  const first=page({login:''});await flush();first.fire('pagehide');
  const next=page({login:'',storage:first.storage});await flush();assert.equal(next.logouts().length,0);
 }else if(scenario==='new tab after last closed requires login'){
  const first=page();await flush();first.fire('pagehide');
  const next=page({id:'new-tab'});await flush();assert.equal(next.logouts().length,1);assert.equal(state().active,false);
 }else if(scenario==='crashed tab expiry requires login'){
  page();await flush();now+=7001;
  const next=page({id:'new-tab'});await flush();assert.equal(next.logouts().length,1);
 }else if(scenario==='multiple tabs preserve live session'){
  const first=page();await flush();const second=page({id:'two'});await flush();
  assert.equal(second.logouts().length,0);first.fire('pagehide');
  const third=page({id:'three'});await flush();assert.equal(third.logouts().length,0);
 }else if(scenario==='explicit logout once with csrf'){
  const current=page();await flush();
  await current.context.window.performFleetLogout();await current.context.window.performFleetLogout();
  const requests=current.logouts();assert.equal(requests.length,1);
  assert.equal(requests[0].credentials,'same-origin');assert.equal(requests[0].headers['X-CSRF-TOKEN'],'test-csrf');
  assert.equal(requests[0].keepalive,true);assert.deepEqual(current.redirects,['/login']);assert.equal(state().active,false);
 }else if(scenario==='cross tab logout event'){
  const current=page();await flush();
  current.fire('storage',{key:'himsFleetLogoutEvent',newValue:String(now)});
  assert.deepEqual(current.redirects,['/login?timeout=1']);
 }else if(scenario==='cross tab inactive state'){
  const current=page();await flush();
  current.fire('storage',{key:STATE,newValue:JSON.stringify({active:false})});
  assert.deepEqual(current.redirects,['/login?timeout=1']);
 }else if(scenario==='idle exactly five minutes'){
  const current=page();await flush();now+=299999;current.tick(1000);assert.equal(current.logouts().length,0);
  now++;current.tick(1000);await flush();assert.equal(current.logouts().length,1);assert.deepEqual(current.redirects,['/login?timeout=1']);
 }else if(scenario==='heartbeat does not extend idle'){
  const current=page();await flush();const initial=state().lastActivityAt;
  now+=299999;current.tick(2000);assert.equal(state().lastActivityAt,initial);
  now++;current.tick(1000);await flush();assert.equal(current.logouts().length,1);
 }else if(scenario==='shared activity preserves session'){
  const current=page();await flush();now+=299000;
  shared.set(STATE,JSON.stringify({...state(),lastActivityAt:now}));now+=1000;current.tick(1000);
  assert.equal(current.logouts().length,0);
 }else if(scenario==='activity preserves authentication generation'){
  const current=page();await flush();current.fire('pointerdown');await flush();
  assert.equal(state().loginId,'auth-one');shared.set(STATE,JSON.stringify({...state(),loginId:'newer-auth'}));
  current.fire('keydown');await flush();assert.equal(state().loginId,'newer-auth');
 }else if(scenario==='network failure leaves navigation listeners active'){
  const first=page({fail:true});await flush();assert.equal(first.listeners.pagehide.length,1);
  first.fire('pagehide');const next=page({storage:first.storage});await flush();assert.equal(next.logouts().length,0);
 }else if(scenario==='genuine relogin after last tab closure'){
  const first=page();await flush();first.fire('pagehide');
  const second=page({id:'new-tab',login:'auth-two'});await flush();
  assert.equal(second.logouts().length,0);assert.equal(state().loginId,'auth-two');
 }else throw Error('Unknown scenario');
 console.log('PASS');
})().catch(error=>{console.error(error);process.exitCode=1;});
JS;
    $process = new Process(['node', '-e', $script, public_path('assets/js/core/session-security.js'), $scenario]);
    $process->setTimeout(20)->mustRun();
    expect(trim($process->getOutput()))->toBe('PASS');
})->with([
    'delayed activity navigation',
    'normal navigation and reload',
    'fresh login replaces stale active storage',
    'fresh login replaces logged out storage',
    'legacy session navigation',
    'new tab after last closed requires login',
    'crashed tab expiry requires login',
    'multiple tabs preserve live session',
    'explicit logout once with csrf',
    'cross tab logout event',
    'cross tab inactive state',
    'idle exactly five minutes',
    'heartbeat does not extend idle',
    'shared activity preserves session',
    'activity preserves authentication generation',
    'network failure leaves navigation listeners active',
    'genuine relogin after last tab closure',
]);

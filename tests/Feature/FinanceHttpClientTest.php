<?php

use App\Exceptions\FinanceIntegrationException;
use App\Services\FinanceHostResolver;
use App\Services\FinanceHttpClient;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlFactory;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const FINANCE_TEST_ENDPOINT = 'https://finance.test/api/v1/integrations/fleet/budgets?cost_center_code=FLEET-01&fiscal_year=2026';
const FINANCE_TEST_KEY = 'fixture-finance-key';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->app->when(FinanceHttpClient::class)
        ->needs(Factory::class)
        ->give(fn (): Factory => Http::getFacadeRoot());
});

function enableFinanceHttpFixture(): void
{
    config([
        'services.finance.enabled' => true,
        'services.finance.budget_read_enabled' => true,
        'services.finance.outbound.base_url' => 'https://finance.test:443/',
        'services.finance.outbound.key' => FINANCE_TEST_KEY,
        'services.finance.outbound.timeout' => '12',
        'services.finance.outbound.connect_timeout' => '4',
        'services.finance.cost_center_code' => 'FLEET-01',
        'services.log1.outbound.key' => 'fixture-log1-key',
        'services.log2.supplier_pickups.inbound.keys' => ['fixture-log2-key'],
    ]);
}

function fakeFinanceDns(array $addresses = ['1.2.3.4']): void
{
    test()->mock(FinanceHostResolver::class)->shouldReceive('addresses')->once()->with('finance.test')->andReturn($addresses);
}

function expectFinanceHttpFailure(string $code, int $year = 2026): void
{
    expect(fn () => app(FinanceHttpClient::class)->getBudgetJson($year))->toThrow(
        fn (FinanceIntegrationException $failure) => expect($failure->errorCode)->toBe($code)
            ->and((string) $failure)->not->toContain(FINANCE_TEST_KEY)
            ->and($failure->getPrevious())->toBeNull(),
    );
}

it('defaults to disabled and requires both read gates even with the reserved write flag enabled', function () {
    Http::fake();
    $this->mock(FinanceHostResolver::class)->shouldNotReceive('addresses');
    expect(config('services.finance.enabled'))->toBeFalse()
        ->and(config('services.finance.budget_read_enabled'))->toBeFalse()
        ->and(config('services.finance.expense_write_enabled'))->toBeFalse();
    expectFinanceHttpFailure('disabled');

    enableFinanceHttpFixture();
    config(['services.finance.enabled' => false, 'services.finance.expense_write_enabled' => true]);
    expectFinanceHttpFailure('disabled');

    config(['services.finance.enabled' => true, 'services.finance.budget_read_enabled' => false]);
    expectFinanceHttpFailure('disabled');
    Http::assertNothingSent();
});

it('fails closed on invalid Finance configuration before looking up the host', function (string $setting, mixed $value) {
    enableFinanceHttpFixture();
    config(['services.finance.'.$setting => $value]);
    $this->mock(FinanceHostResolver::class)->shouldNotReceive('addresses');
    Http::fake();

    expectFinanceHttpFailure('not_configured');
    Http::assertNothingSent();
})->with([
    'empty URL' => ['outbound.base_url', ''],
    'plain HTTP' => ['outbound.base_url', 'http://finance.test'],
    'loopback literal' => ['outbound.base_url', 'https://127.0.0.1'],
    'IPv6 literal' => ['outbound.base_url', 'https://[::1]'],
    'numeric host' => ['outbound.base_url', 'https://2130706433'],
    'userinfo' => ['outbound.base_url', 'https://user:secret@finance.test'],
    'nonstandard port' => ['outbound.base_url', 'https://finance.test:8443'],
    'local hostname' => ['outbound.base_url', 'https://finance.localhost'],
    'encoded path' => ['outbound.base_url', 'https://finance.test/%2e%2e'],
    'duplicate API prefix' => ['outbound.base_url', 'https://finance.test/api/v1'],
    'query string' => ['outbound.base_url', 'https://finance.test/?test=1'],
    'fragment' => ['outbound.base_url', 'https://finance.test/#test'],
    'missing key without LOG1 fallback' => ['outbound.key', null],
    'header injection' => ['outbound.key', "fixture\r\nHeader: example"],
    'missing cost center' => ['cost_center_code', ''],
    'multiple cost centers' => ['cost_center_code', 'PILOT-001,PILOT-002'],
    'different cost center' => ['cost_center_code', 'FLEET-02'],
    'zero timeout' => ['outbound.timeout', 0],
    'excessive timeout' => ['outbound.timeout', 31],
    'invalid timeout' => ['outbound.timeout', '10s'],
    'larger connection timeout' => ['outbound.connect_timeout', 13],
    'non-integer connection timeout' => ['outbound.connect_timeout', 4.5],
    'boolean connection timeout' => ['outbound.connect_timeout', true],
]);

it('rejects fiscal years outside four digits before looking up the host', function (int $year) {
    enableFinanceHttpFixture();
    $this->mock(FinanceHostResolver::class)->shouldNotReceive('addresses');
    Http::fake();

    expectFinanceHttpFailure('invalid_year', $year);
    Http::assertNothingSent();
})->with([0, -2026, 999, 10000]);

it('rejects unsafe DNS answers before sending HTTP', function (array $addresses, string $code) {
    enableFinanceHttpFixture();
    fakeFinanceDns($addresses);
    Http::fake();

    expectFinanceHttpFailure($code);
    Http::assertNothingSent();
})->with([
    'no resolution' => [[], 'connection_failed'],
    'mixed public and private' => [['1.2.3.4', '10.0.0.5'], 'unsafe_destination'],
    'loopback' => [['127.0.0.1'], 'unsafe_destination'],
    'link-local' => [['169.254.169.254'], 'unsafe_destination'],
    'carrier-grade NAT' => [['100.64.0.1'], 'unsafe_destination'],
    'documentation range' => [['192.0.2.1'], 'unsafe_destination'],
    'reserved range' => [['240.0.0.1'], 'unsafe_destination'],
    'deprecated 6to4 relay' => [['192.88.99.1'], 'unsafe_destination'],
    'multicast' => [['224.0.0.1'], 'unsafe_destination'],
]);

it('uses one pinned HTTPS GET with Finance credentials, bounded timeouts, and no database access', function () {
    enableFinanceHttpFixture();
    fakeFinanceDns();
    Http::fake([FINANCE_TEST_ENDPOINT => Http::response(['fixture' => '9007199254740993.0001'])]);
    Http::globalMiddleware(fn (callable $handler) => function ($request, array $options) use ($handler) {
        expect($options)->toMatchArray([
            'timeout' => 12,
            'connect_timeout' => 4,
            'verify' => true,
            'proxy' => '',
            'debug' => false,
            'allow_redirects' => false,
            'protocols' => ['https'],
            'curl' => [
                CURLOPT_RESOLVE => ['finance.test:443:1.2.3.4'],
            ],
        ]);
        $curlFactory = new CurlFactory(0);
        $curlFactory->release($curlFactory->create($request, $options));

        return $handler($request, $options);
    });

    DB::enableQueryLog();
    $payload = app(FinanceHttpClient::class)->getBudgetJson(2026);
    expect(DB::getQueryLog())->toBeEmpty();
    DB::disableQueryLog();

    expect($payload->fixture)->toBe('9007199254740993.0001');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === FINANCE_TEST_ENDPOINT
        && $request->hasHeader('Accept', 'application/json')
        && $request->header('X-API-Key') === [FINANCE_TEST_KEY]
        && $request->body() === '');
    expect(config('services.log1.outbound.key'))->toBe('fixture-log1-key')
        ->and(config('services.log2.supplier_pickups.inbound.keys'))->toBe(['fixture-log2-key']);
});

it('sanitizes provider failures and logs only their error code', function (int $status, string $code) {
    enableFinanceHttpFixture();
    fakeFinanceDns();
    Log::spy();
    Http::fake([FINANCE_TEST_ENDPOINT => Http::response(
        ['providerDiagnostic' => FINANCE_TEST_KEY],
        $status,
        ['Location' => 'https://untrusted.test/redirect', 'Retry-After' => '3600'],
    )]);

    expectFinanceHttpFailure($code);
    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->with('Finance budget request failed.', ['code' => $code])->once();
})->with([
    'redirect' => [302, 'redirect_rejected'],
    'bad credential' => [401, 'authentication_failed'],
    'missing scope' => [403, 'forbidden'],
    'resource missing' => [404, 'not_found'],
    'request validation' => [422, 'request_rejected'],
    'rate limit' => [429, 'rate_limited'],
    'other server error' => [500, 'unavailable'],
]);

it('retries an eligible gateway failure once', function () {
    enableFinanceHttpFixture();
    fakeFinanceDns();
    Http::fakeSequence(FINANCE_TEST_ENDPOINT)->push([], 503)->push([]);

    expect(app(FinanceHttpClient::class)->getBudgetJson(2026))->toBe([]);
    Http::assertSentCount(2);
});

it('counts retries in its shared rolling allowance and resumes after the window', function () {
    enableFinanceHttpFixture();
    $this->mock(FinanceHostResolver::class)->shouldReceive('addresses')->times(61)->with('finance.test')->andReturn(['1.2.3.4']);
    Http::fakeSequence(FINANCE_TEST_ENDPOINT)->push([], 503)->whenEmpty(Http::response([]));
    $client = app(FinanceHttpClient::class);
    $this->freezeTime();

    for ($request = 0; $request < 59; $request++) {
        expect($client->getBudgetJson(2026))->toBe([]);
    }
    expectFinanceHttpFailure('rate_limited');
    Http::assertSentCount(60);

    $this->travel(61)->seconds();
    expect($client->getBudgetJson(2026))->toBe([]);
    Http::assertSentCount(61);
});

it('honors Retry-After across subsequent requests without retrying a 429', function () {
    enableFinanceHttpFixture();
    $this->mock(FinanceHostResolver::class)->shouldReceive('addresses')->times(3)->with('finance.test')->andReturn(['1.2.3.4']);
    Http::fakeSequence(FINANCE_TEST_ENDPOINT)->push([], 429, ['Retry-After' => '90'])->push([]);
    $this->freezeSecond();

    expectFinanceHttpFailure('rate_limited');
    $this->travel(61)->seconds();
    expectFinanceHttpFailure('rate_limited');
    Http::assertSentCount(1);

    $this->travel(30)->seconds();
    expect(app(FinanceHttpClient::class)->getBudgetJson(2026))->toBe([]);
    Http::assertSentCount(2);
});

it('rejects credentials reflected in an otherwise successful response', function () {
    enableFinanceHttpFixture();
    fakeFinanceDns();
    Http::fake([FINANCE_TEST_ENDPOINT => Http::response([
        'data' => [['department' => 'Echo: '.FINANCE_TEST_KEY]],
    ])]);

    expectFinanceHttpFailure('invalid_response');
});

it('stops buffering an oversized transfer without retrying or passing on the transport error', function () {
    enableFinanceHttpFixture();
    fakeFinanceDns();
    $attempts = 0;
    Http::fake(function (Request $request, array $options) use (&$attempts) {
        $attempts++;
        $sink = $options['sink'];
        expect($sink->write(str_repeat('a', 1_048_576)))->toBe(1_048_576)
            ->and($sink->write('b'))->toBe(0)
            ->and($sink->getSize())->toBe(1_048_576);

        throw new TransferException(FINANCE_TEST_KEY);
    });

    expectFinanceHttpFailure('invalid_response');
    expect($attempts)->toBe(1);
});

it('stops after two connection timeouts and redacts transport diagnostics', function () {
    enableFinanceHttpFixture();
    fakeFinanceDns();
    Log::spy();
    $sequence = Http::fakeSequence(FINANCE_TEST_ENDPOINT)
        ->pushFailedConnection('Timed out using '.FINANCE_TEST_KEY)
        ->pushFailedConnection('Timed out using '.FINANCE_TEST_KEY);

    expectFinanceHttpFailure('connection_failed');
    expect($sequence->isEmpty())->toBeTrue();
    Log::shouldHaveReceived('warning')->with('Finance budget request failed.', ['code' => 'connection_failed'])->once();
});

it('rejects malformed or non-JSON success responses', function (string $body, string $contentType) {
    enableFinanceHttpFixture();
    fakeFinanceDns();
    Http::fake([FINANCE_TEST_ENDPOINT => Http::response($body, 200, ['Content-Type' => $contentType])]);

    expectFinanceHttpFailure('invalid_response');
    Http::assertSentCount(1);
})->with([
    'invalid JSON' => ['{'.FINANCE_TEST_KEY, 'application/json'],
    'scalar JSON' => ['"text"', 'application/json'],
    'HTML response' => ['{"valid":"json"}', 'text/html'],
    'oversized response' => fn () => ['["'.str_repeat('x', 1_048_576).'"]', 'application/json'],
]);

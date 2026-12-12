<?php

use App\Http\Middleware\FleetModuleAccess;
use App\Http\Middleware\FleetModuleAction;
use App\Http\Middleware\FleetSessionSecurity;
use App\Http\Middleware\PreventBackHistory;
use App\Http\Middleware\RejectRetiredFinanceAccounts;
use App\Services\FinanceExpenseEvidenceDelivery;
use App\Support\Log1IntegrationResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
        |--------------------------------------------------------------------------
        | Trusted Proxies
        |--------------------------------------------------------------------------
        |
        | The application is deployed behind a reverse proxy/container
        | network. Trust forwarded client IP information so Request::ip()
        | can resolve the original client address.
        |
        */
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_HOST |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO
        );

        // A protected file is encrypted with exactly the password typed, spaces included.
        $middleware->trimStrings(except: ['export_password', 'export_password_confirmation']);

        $middleware->web(append: [RejectRetiredFinanceAccounts::class]);

        $middleware->alias([
            'fleet.module' => FleetModuleAccess::class,
            'fleet.action' => FleetModuleAction::class,
            'prevent.back.history' => PreventBackHistory::class,
            'session.security' => FleetSessionSecurity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['export_password', 'export_password_confirmation']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->report(function (Throwable $failure): ?bool {
            if (app()->bound('request') && request()->is('api/v1/integrations/finance/evidence/*', 'api/v1/integrations/finance/evidence')) {
                return false;
            }
            if (! app()->bound('request') || ! request()->routeIs('integrations.log1.*transport-status', 'integrations.log2.*transport-status')) {
                return null;
            }

            Log::error(request()->routeIs('integrations.log2.*') ? 'LOG 2 integration request failed' : 'LOG 1 integration request failed', [
                'request_id' => Log1IntegrationResponse::requestId(request()),
                'exception_type' => $failure::class,
            ]);

            return false;
        });

        $exceptions->render(function (Throwable $failure, Request $request): ?Response {
            if ($request->is('api/v1/integrations/finance/evidence/*', 'api/v1/integrations/finance/evidence')) {
                return response('', $failure instanceof HttpExceptionInterface ? $failure->getStatusCode() : 503, FinanceExpenseEvidenceDelivery::HEADERS);
            }
            if (! $request->routeIs('integrations.log1.*transport-status', 'integrations.log2.*transport-status')) {
                return null;
            }

            return Log1IntegrationResponse::prepare(
                Log1IntegrationResponse::error($request, 503, 'SERVICE_UNAVAILABLE', 'Integration is temporarily unavailable.'),
                Log1IntegrationResponse::requestId($request),
            );
        });
    })
    ->create();

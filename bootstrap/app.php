<?php

use App\Http\JsonApi\ErrorResponse;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitPrincipal;
use App\Http\Middleware\RejectUnstorableText;
use App\Http\Middleware\UseSchemeOfAppUrl;
use App\Modules\Identity\Http\Middleware\AuthenticatePrincipal;
use App\Modules\Tenancy\Http\Middleware\EstablishTenantContext;
use App\Modules\Tenancy\Http\Middleware\LimitTenant;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'principal' => AuthenticatePrincipal::class,
            'tenant' => EstablishTenantContext::class,
            'limit.principal' => LimitPrincipal::class,
            'limit.tenant' => LimitTenant::class,
        ]);

        // The networks are in config/trustedproxy.php. A caller can forge the other headers, such as the host.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR);
        $middleware->prepend(UseSchemeOfAppUrl::class);

        // Route models can only be found once the tenant is known.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: AuthenticatePrincipal::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EstablishTenantContext::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: LimitTenant::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->api(prepend: [
            RejectUnstorableText::class,
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Request::is() matches nothing when the URL holds invalid UTF-8.
        $isApi = fn (Request $request): bool => str_starts_with($request->path(), 'api/');

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $isApi($request) || $request->expectsJson(),
        );

        $exceptions->render(fn (Throwable $e, Request $request) => $isApi($request) ? ErrorResponse::from($e) : null);
    })->create();

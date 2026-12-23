<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectUnstorableText;
use App\Modules\Identity\Http\Middleware\AuthenticatePrincipal;
use App\Modules\Tenancy\Http\Middleware\EstablishTenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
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
        ]);

        // Route models can only be found once the tenant is known.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: AuthenticatePrincipal::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EstablishTenantContext::class);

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
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Validation catches duplicates first, so this means a simultaneous request won.
        $exceptions->render(fn (UniqueConstraintViolationException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'This conflicts with an existing record.'], 409)
            : null);
    })->create();

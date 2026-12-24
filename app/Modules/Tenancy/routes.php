<?php

use App\Modules\Tenancy\Http\Controllers\ApiClientController;
use App\Modules\Tenancy\Http\Controllers\MemberController;
use App\Modules\Tenancy\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

Route::middleware(['principal', 'limit.principal'])->group(function () {
    Route::get('tenants', [TenantController::class, 'index'])
        ->middleware(CheckToken::using('tenants:read'))
        ->name('tenants.index');
    Route::post('tenants', [TenantController::class, 'store'])
        ->middleware(CheckToken::using('tenants:write'))
        ->name('tenants.store');
});

Route::middleware(['principal', 'tenant', 'limit.tenant'])->prefix('tenants/{tenant}')->whereUuid('tenant')->group(function () {
    Route::get('/', [TenantController::class, 'show'])
        ->middleware(CheckToken::using('tenants:read'))
        ->name('tenants.show');
    Route::delete('/', [TenantController::class, 'destroy'])
        ->middleware(CheckToken::using('tenants:write'))
        ->name('tenants.destroy');

    Route::get('members', [MemberController::class, 'index'])
        ->middleware(CheckToken::using('members:read'))
        ->name('members.index');
    Route::apiResource('members', MemberController::class)
        ->only(['store', 'destroy'])
        ->whereUuid('member')
        ->middleware(CheckToken::using('members:write'));
    Route::patch('members/{member}', [MemberController::class, 'update'])
        ->whereUuid('member')
        ->middleware(CheckToken::using('members:write'))
        ->name('members.update');

    Route::get('api-clients', [ApiClientController::class, 'index'])
        ->middleware(CheckToken::using('clients:read'))
        ->name('api-clients.index');
    Route::apiResource('api-clients', ApiClientController::class)
        ->only(['store', 'destroy'])
        ->parameters(['api-clients' => 'apiClient'])
        ->whereUuid('apiClient')
        ->middleware(CheckToken::using('clients:write'));
});

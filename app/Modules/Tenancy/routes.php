<?php

use App\Modules\Tenancy\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

Route::middleware('principal')->group(function () {
    Route::get('tenants', [TenantController::class, 'index'])
        ->middleware(CheckToken::using('tenants:read'))
        ->name('tenants.index');
    Route::post('tenants', [TenantController::class, 'store'])
        ->middleware(CheckToken::using('tenants:write'))
        ->name('tenants.store');
});

Route::middleware(['principal', 'tenant'])->prefix('tenants/{tenant}')->whereUuid('tenant')->group(function () {
    Route::get('/', [TenantController::class, 'show'])
        ->middleware(CheckToken::using('tenants:read'))
        ->name('tenants.show');
});

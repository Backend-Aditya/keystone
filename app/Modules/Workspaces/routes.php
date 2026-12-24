<?php

use App\Modules\Workspaces\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

Route::middleware(['principal', 'tenant', 'limit.tenant'])->prefix('tenants/{tenant}')->whereUuid(['tenant', 'workspace'])->group(function () {
    Route::apiResource('workspaces', WorkspaceController::class)
        ->only(['index', 'show'])
        ->middleware(CheckToken::using('workspaces:read'));
    Route::apiResource('workspaces', WorkspaceController::class)
        ->only(['store', 'destroy'])
        ->middleware(CheckToken::using('workspaces:write'));
    Route::patch('workspaces/{workspace}', [WorkspaceController::class, 'update'])
        ->middleware(CheckToken::using('workspaces:write'))
        ->name('workspaces.update');
});

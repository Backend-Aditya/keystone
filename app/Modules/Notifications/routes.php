<?php

use App\Modules\Notifications\Http\Controllers\ActivityController;
use App\Modules\Notifications\Http\Controllers\AuditController;
use App\Modules\Notifications\Http\Controllers\NotificationController;
use App\Modules\Notifications\Http\Controllers\UsageController;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

Route::middleware(['principal', 'tenant', 'limit.tenant'])->prefix('tenants/{tenant}')->whereUuid(['tenant', 'notification'])->group(function () {
    Route::get('activity', [ActivityController::class, 'index'])
        ->middleware(CheckToken::using('activity:read'))
        ->name('activity.index');
    Route::get('audit-log', [AuditController::class, 'index'])
        ->middleware(CheckToken::using('audit:read'))
        ->name('audit-log.index');
    Route::get('usage', [UsageController::class, 'show'])
        ->middleware(CheckToken::using('usage:read'))
        ->name('usage.show');
    Route::get('notifications', [NotificationController::class, 'index'])
        ->middleware(CheckToken::using('notifications:read'))
        ->name('notifications.index');
    Route::patch('notifications/{notification}', [NotificationController::class, 'update'])
        ->middleware(CheckToken::using('notifications:write'))
        ->name('notifications.update');
});

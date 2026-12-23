<?php

use Illuminate\Support\Facades\Route;

Route::name('api.')->group(function () {
    Route::get('openapi.yaml', fn () => response()->file(base_path('openapi.yaml'), ['Content-Type' => 'application/yaml']))
        ->name('openapi');

    require app_path('Modules/Identity/routes.php');
    require app_path('Modules/Tenancy/routes.php');
    require app_path('Modules/Workspaces/routes.php');
    require app_path('Modules/Notifications/routes.php');
});

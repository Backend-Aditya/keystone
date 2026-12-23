<?php

use Illuminate\Support\Facades\Route;

Route::name('api.')->group(function () {
    require app_path('Modules/Identity/routes.php');
});

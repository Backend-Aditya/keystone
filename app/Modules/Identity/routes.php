<?php

use App\Modules\Identity\Http\Controllers\CurrentTokenController;
use Illuminate\Support\Facades\Route;

Route::middleware('principal')->group(function () {
    Route::delete('token', [CurrentTokenController::class, 'destroy'])->name('token.destroy');
});

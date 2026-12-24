<?php

// Runs inside the app's container, and queues a job there.

use App\Telemetry\Telemetry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

require '/app/vendor/autoload.php';

$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$app->make(Telemetry::class)->span('request', function (): void {
    // Queued when this object is destroyed, so it must not be returned.
    Artisan::queue('inspire')->onConnection('database');
});

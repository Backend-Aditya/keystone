<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('events:prune')->daily();
Schedule::command('usage:flush')->everyMinute();
Schedule::command('audit:verify')->daily();
Schedule::command('cache:prune-stale-tags tenants')->hourly();

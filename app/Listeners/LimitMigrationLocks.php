<?php

namespace App\Listeners;

use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;

/**
 * Makes a migration give up when it cannot lock a table soon. Every later query on the table waits behind it.
 */
final class LimitMigrationLocks
{
    public function handle(MigrationStarted $event): void
    {
        if ($event->method === 'up') {
            DB::statement("SET lock_timeout = '5s'");
        }
    }
}

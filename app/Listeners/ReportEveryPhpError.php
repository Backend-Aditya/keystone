<?php

namespace App\Listeners;

/**
 * Octane's FrankenPHP worker handles each request under an "@", which would silence every PHP warning and notice.
 * Report them again, so that Laravel turns them into exceptions as it does everywhere else.
 */
final class ReportEveryPhpError
{
    public function handle(object $event): void
    {
        error_reporting(-1);
    }
}

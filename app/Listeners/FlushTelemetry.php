<?php

namespace App\Listeners;

use App\Telemetry\Telemetry;

/**
 * Sends the telemetry of a request once its response has been sent, so that nobody waits for it.
 */
final readonly class FlushTelemetry
{
    public function __construct(private Telemetry $telemetry) {}

    public function handle(object $event): void
    {
        $this->telemetry->flush();
    }
}

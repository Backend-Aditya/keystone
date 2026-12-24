<?php

namespace App\Telemetry;

/**
 * Sends the telemetry of a command that never ends, every few seconds. Each one needs its own instance.
 */
final class PeriodicFlush
{
    private const int INTERVAL_SECONDS = 5;

    private float $flushedAt = 0;

    public function __construct(private readonly Telemetry $telemetry) {}

    public function __invoke(): void
    {
        $now = hrtime(true) / 1e9;

        if ($now - $this->flushedAt >= self::INTERVAL_SECONDS) {
            $this->flushedAt = $now;
            $this->telemetry->flush();
        }
    }
}

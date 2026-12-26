<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Events\OutboxRelay;
use App\Telemetry\PeriodicFlush;
use App\Telemetry\Telemetry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;

#[Signature('events:relay {--stop-when-empty : Stop once every saved event is published} {--batch=100 : Events per transaction}')]
#[Description('Publish saved tenant events to Kafka')]
class RelayEvents extends Command
{
    private const int MAX_BACKOFF_SECONDS = 30;

    private const int MEASURE_SECONDS = 15;

    private bool $shouldStop = false;

    /**
     * Execute the console command.
     */
    public function handle(OutboxRelay $relay, Telemetry $telemetry): int
    {
        return $telemetry->untraced(fn (): int => $this->relay($relay, $telemetry, new PeriodicFlush($telemetry)));
    }

    private function relay(OutboxRelay $relay, Telemetry $telemetry, PeriodicFlush $flush): int
    {
        // Only for a tidy stop: a relay killed in the middle publishes its batch again, and consumers ignore repeats.
        $this->trap(fn () => [SIGTERM, SIGINT], function (): void {
            $this->shouldStop = true;
        });

        $failures = 0;
        $measuredAt = null;

        while (! $this->shouldStop) {
            $flush();

            try {
                // Before publishing, so that it also reports while Kafka is down.
                if ($measuredAt === null || hrtime(true) / 1e9 - $measuredAt >= self::MEASURE_SECONDS) {
                    $telemetry->gauge('keystone_outbox_oldest_seconds', $relay->oldestWaitingSeconds());
                    // The last values are sent again and again, so alerts need to know how old they are.
                    $telemetry->gauge('keystone_outbox_measured_at_seconds', now()->getTimestamp());
                    $measuredAt = hrtime(true) / 1e9;
                }

                $published = $relay->publishBatch((int) $this->option('batch'));
                $failures = 0;
            } catch (Throwable $e) {
                if ($this->option('stop-when-empty')) {
                    throw $e;
                }

                report($e);
                Sleep::for(min(2 ** $failures++, self::MAX_BACKOFF_SECONDS))->seconds();

                continue;
            }

            if ($published === 0 && $this->option('stop-when-empty')) {
                break;
            }

            // Null means another relay is working, so this one waits to take over.
            if ($published === 0 || $published === null) {
                Sleep::for(500)->milliseconds();
            }
        }

        return self::SUCCESS;
    }
}

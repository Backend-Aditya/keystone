<?php

namespace App\Telemetry;

use Closure;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;

/**
 * Makes transports that share one pause, so that a collector that hangs delays a worker once and not once per signal.
 */
final class LimitedTransportFactory implements TransportFactoryInterface
{
    private const int PAUSE_SECONDS = 30;

    private int $pausedUntil = 0;

    /**
     * @param  Closure(): int  $clock
     */
    public function __construct(private readonly TransportFactoryInterface $transports, private readonly Closure $clock) {}

    /**
     * @param  array<string, string|list<string>>  $headers
     * @return LimitedTransport<string>
     */
    public function create(
        string $endpoint,
        string $contentType,
        array $headers = [],
        $compression = null,
        float $timeout = 10.,
        int $retryDelay = 100,
        int $maxRetries = 3,
        ?string $cacert = null,
        ?string $cert = null,
        ?string $key = null,
    ): LimitedTransport {
        // Each attempt can take the whole timeout, so there is only one.
        return new LimitedTransport(
            $this->transports->create(endpoint: $endpoint, contentType: $contentType, headers: $headers, compression: $compression, timeout: $timeout, maxRetries: 0, cacert: $cacert, cert: $cert, key: $key),
            $this,
        );
    }

    public function isPaused(): bool
    {
        return ($this->clock)() < $this->pausedUntil;
    }

    public function pause(): void
    {
        $this->pausedUntil = ($this->clock)() + self::PAUSE_SECONDS;
    }
}

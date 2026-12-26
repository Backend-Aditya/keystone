<?php

namespace App\Telemetry;

use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Throwable;

/**
 * @template-covariant TContentType of string
 *
 * @implements TransportInterface<TContentType>
 */
final readonly class LimitedTransport implements TransportInterface
{
    /**
     * @param  TransportInterface<TContentType>  $transport
     */
    public function __construct(private TransportInterface $transport, private LimitedTransportFactory $limit) {}

    public function contentType(): string
    {
        return $this->transport->contentType();
    }

    /**
     * @return FutureInterface<string|null>
     */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        if ($this->limit->isPaused()) {
            return new CompletedFuture(null);
        }

        try {
            return new CompletedFuture($this->transport->send($payload, $cancellation)->await());
        } catch (Throwable $e) {
            $this->limit->pause();

            return new ErrorFuture($e);
        }
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->forceFlush($cancellation);
    }
}

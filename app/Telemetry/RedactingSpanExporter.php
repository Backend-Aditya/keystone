<?php

namespace App\Telemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

final readonly class RedactingSpanExporter implements SpanExporterInterface
{
    public function __construct(private SpanExporterInterface $exporter, private Redactor $redactor) {}

    /**
     * @param  iterable<SpanDataInterface>  $batch
     * @return FutureInterface<bool>
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $redacted = [];

        foreach ($batch as $span) {
            $redacted[] = new RedactedSpan($span, $this->redactor);
        }

        return $this->exporter->export($redacted, $cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->exporter->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->exporter->forceFlush($cancellation);
    }
}

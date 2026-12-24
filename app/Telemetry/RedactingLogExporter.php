<?php

namespace App\Telemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;

final readonly class RedactingLogExporter implements LogRecordExporterInterface
{
    public function __construct(private LogRecordExporterInterface $exporter, private Redactor $redactor) {}

    /**
     * @param  iterable<ReadableLogRecord>  $batch
     * @return FutureInterface<bool>
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $redacted = [];

        foreach ($batch as $record) {
            $redacted[] = new RedactedLogRecord($record, $this->redactor);
        }

        return $this->exporter->export($redacted, $cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->exporter->forceFlush($cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->exporter->shutdown($cancellation);
    }
}

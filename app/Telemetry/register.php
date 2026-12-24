<?php

/*
 * Adds the exporter "keystone" for traces, logs and metrics. Composer loads this file early, because the SDK reads its
 * settings before Laravel exists.
 *
 * The SDK replaces a factory by a new one without arguments, unless it can be called.
 */

use App\Telemetry\LimitedTransportFactory;
use App\Telemetry\RedactingLogExporter;
use App\Telemetry\RedactingSpanExporter;
use App\Telemetry\Redactor;
use OpenTelemetry\Contrib\Otlp\LogsExporterFactory;
use OpenTelemetry\Contrib\Otlp\MetricExporterFactory;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporterFactory;
use OpenTelemetry\SDK\Logs\LogRecordExporterFactoryInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricExporterFactoryInterface;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

(static function (): void {
    $transports = new LimitedTransportFactory(new OtlpHttpTransportFactory, time(...));

    Registry::registerSpanExporterFactory('keystone', new readonly class($transports) implements SpanExporterFactoryInterface
    {
        public function __construct(private LimitedTransportFactory $transports) {}

        public function __invoke(): self
        {
            return $this;
        }

        public function create(): SpanExporterInterface
        {
            return new RedactingSpanExporter((new SpanExporterFactory($this->transports))->create(), new Redactor);
        }
    });

    Registry::registerLogRecordExporterFactory('keystone', new readonly class($transports) implements LogRecordExporterFactoryInterface
    {
        public function __construct(private LimitedTransportFactory $transports) {}

        public function __invoke(): self
        {
            return $this;
        }

        public function create(): LogRecordExporterInterface
        {
            return new RedactingLogExporter((new LogsExporterFactory($this->transports))->create(), new Redactor);
        }
    });

    Registry::registerMetricExporterFactory('keystone', new readonly class($transports) implements MetricExporterFactoryInterface
    {
        public function __construct(private LimitedTransportFactory $transports) {}

        public function __invoke(): self
        {
            return $this;
        }

        public function create(): MetricExporterInterface
        {
            // The app's metrics are numbers without values to hide.
            return (new MetricExporterFactory($this->transports))->create();
        }
    });
})();

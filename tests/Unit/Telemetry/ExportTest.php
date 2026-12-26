<?php

use App\Telemetry\LimitedTransport;
use App\Telemetry\LimitedTransportFactory;
use App\Telemetry\RedactingLogExporter;
use App\Telemetry\RedactingSpanExporter;
use App\Telemetry\Redactor;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

it('redacts everything a span can hold', function () {
    $sent = new InMemoryExporter;
    $tracer = (new TracerProvider(new SimpleSpanProcessor(new RedactingSpanExporter($sent, new Redactor))))->getTracer('test');
    $span = $tracer->spanBuilder('mail ada@example.com')->setAttribute('url.query', 'code=abc')->startSpan();
    $span->recordException(new RuntimeException('Unknown user ada@example.com'));
    $span->addLink($tracer->spanBuilder('other')->startSpan()->getContext(), ['email' => 'ada@example.com']);
    $span->setStatus('Error', 'Unknown user ada@example.com')->end();
    $data = $sent->getSpans()[0];

    expect($data->getName())->toBe('mail [redacted]')
        ->and($data->getAttributes()->toArray())->toBe([])
        ->and($data->getStatus()->getDescription())->toBe('Unknown user [redacted]')
        ->and($data->getEvents()[0]->getAttributes()->get('exception.message'))->toBe('Unknown user [redacted]')
        ->and($data->getEvents()[0]->getAttributes()->get('exception.stacktrace'))->not->toContain('ada@example.com')
        ->and($data->getLinks()[0]->getAttributes()->toArray())->toBe(['email' => '[redacted]'])
        ->and($data->getTraceId())->toBe($span->getContext()->getTraceId());
});

it('redacts everything a log entry can hold', function () {
    $sent = new InMemoryLogExporter;
    $logger = LoggerProvider::builder()->addLogRecordProcessor(new SimpleLogRecordProcessor(new RedactingLogExporter($sent, new Redactor)))->build()->getLogger('test');
    $logger->emit((new LogRecord('Unknown user ada@example.com'))->setSeverityText('error')->setAttribute('context', ['password' => 'x', 'tenant' => 'acme']));
    $record = $sent->getStorage()[0];

    expect($record->getBody())->toBe('Unknown user [redacted]')
        ->and($record->getSeverityText())->toBe('error')
        ->and($record->getAttributes()->toArray())->toBe(['context' => ['password' => '[redacted]', 'tenant' => 'acme']]);
});

it('stops trying for a while after a failure, for every signal', function () {
    $time = 100;
    $answers = [new ErrorFuture(new RuntimeException('down')), new CompletedFuture('ok'), new CompletedFuture('ok')];
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('send')->times(3)->andReturnUsing(function () use (&$answers) {
        return array_shift($answers);
    });
    $factory = Mockery::mock(TransportFactoryInterface::class);
    $factory->shouldReceive('create')->twice()->withSomeOfArgs(1.0, 0)->andReturn($transport);
    $limited = new LimitedTransportFactory($factory, function () use (&$time) {
        return $time;
    });
    $spans = $limited->create('http://localhost', 'application/json', timeout: 1.0);
    $logs = $limited->create('http://localhost', 'application/json', timeout: 1.0);

    expect($spans)->toBeInstanceOf(LimitedTransport::class)
        ->and(fn () => $spans->send('1')->await())->toThrow(RuntimeException::class, 'down')
        // Dropped, without a request. This is no error, or each one would be logged.
        ->and($logs->send('2')->await())->toBeNull();

    $time += 30;

    expect($logs->send('3')->await())->toBe('ok')
        ->and($spans->send('4')->await())->toBe('ok');
});

it('gives the SDK exporters that redact and share a pause', function () {
    $transport = fn (object $exporter): LimitedTransport => (fn () => $this->transport)->call($exporter);
    $inner = fn (object $exporter): object => (fn () => $this->exporter)->call($exporter);
    $limit = fn (LimitedTransport $transport): LimitedTransportFactory => (fn () => $this->limit)->call($transport);
    $spans = Registry::spanExporterFactory('keystone')->create();
    $logs = Registry::logRecordExporterFactory('keystone')->create();
    $metrics = Registry::metricExporterFactory('keystone')->create();

    expect($spans)->toBeInstanceOf(RedactingSpanExporter::class)
        ->and($logs)->toBeInstanceOf(RedactingLogExporter::class)
        ->and($limit($transport($inner($spans))))
        ->toBe($limit($transport($inner($logs))))
        ->toBe($limit($transport($metrics)));
});

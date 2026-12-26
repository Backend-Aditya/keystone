<?php

namespace App\Telemetry;

use Closure;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Throwable;

/**
 * The app's own traces and metrics. While telemetry is off, nothing here has an effect.
 */
final readonly class Telemetry
{
    private const string NAME = 'keystone';

    /**
     * Run the callback in a span.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  array<non-empty-string, string|int|float|bool>  $attributes
     * @param  string|null  $parent  continue this trace, or start a new one if it is not valid. Null stays in the current one.
     * @param  SpanKind::KIND_*  $kind
     * @return T
     */
    public function span(string $name, Closure $callback, array $attributes = [], ?string $parent = null, int $kind = SpanKind::KIND_INTERNAL): mixed
    {
        $context = $parent === null
            ? Context::getCurrent()
            : TraceContextPropagator::getInstance()->extract([TraceContextPropagator::TRACEPARENT => $parent], context: Span::getInvalid()->storeInContext(Context::getCurrent()));
        $span = Globals::tracerProvider()->getTracer(self::NAME)
            ->spanBuilder($name === '' ? 'unnamed' : $name)
            ->setParent($context)
            ->setSpanKind($kind)
            ->setAttributes($attributes)
            ->startSpan();
        $scope = $span->storeInContext($context)->activate();

        try {
            return $callback();
        } catch (Throwable $e) {
            $span->recordException($e)->setStatus(StatusCode::STATUS_ERROR);

            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /**
     * Run the callback outside every trace. Spans inside it are dropped, except those that name a parent.
     *
     * A worker's command never ends, so what it does between two events would otherwise join one endless trace.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function untraced(Closure $callback): mixed
    {
        $ignored = SpanContext::create(str_repeat('1', 32), str_repeat('1', 16), TraceFlags::DEFAULT);
        $scope = Span::wrap($ignored)->storeInContext(Context::getCurrent())->activate();

        try {
            return $callback();
        } finally {
            $scope->detach();
        }
    }

    /**
     * The current trace as a W3C header, to continue it elsewhere.
     */
    public function traceParent(): ?string
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier);

        return $carrier[TraceContextPropagator::TRACEPARENT] ?? null;
    }

    public function gauge(string $name, float $value): void
    {
        Globals::meterProvider()->getMeter(self::NAME)->createGauge($name)->record($value);
    }

    /**
     * Send what has been collected.
     */
    public function flush(): void
    {
        foreach ([Globals::tracerProvider(), Globals::loggerProvider(), Globals::meterProvider()] as $provider) {
            if ($provider instanceof TracerProviderInterface || $provider instanceof LoggerProviderInterface || $provider instanceof MeterProviderInterface) {
                $provider->forceFlush();
            }
        }
    }
}

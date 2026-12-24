<?php

use App\Telemetry\Telemetry;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;

beforeEach(function () {
    $this->telemetry = app(Telemetry::class);
});

it('ends a span and forgets it, even when the work fails', function () {
    $spans = recordSpans();

    expect(fn () => $this->telemetry->span('work', fn () => throw new RuntimeException('broken')))->toThrow(RuntimeException::class, 'broken')
        ->and(Span::getCurrent()->getContext()->isValid())->toBeFalse()
        ->and($spans)->toHaveCount(1)
        ->and($spans[0]->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
        ->and($spans[0]->getEvents()[0]->getAttributes()->get('exception.message'))->toBe('broken');
});

it('puts a span in the current trace, and returns the result', function () {
    $spans = recordSpans();

    $result = $this->telemetry->span('outer', fn () => $this->telemetry->span('inner', fn () => 'done', ['kind' => 'test']));

    expect($result)->toBe('done')
        ->and($spans[0]->getName())->toBe('inner')
        ->and($spans[0]->getAttributes()->toArray())->toBe(['kind' => 'test'])
        ->and($spans[0]->getParentSpanId())->toBe($spans[1]->getSpanId())
        ->and($spans[0]->getTraceId())->toBe($spans[1]->getTraceId());
});

it('continues a trace from elsewhere', function () {
    $spans = recordSpans();
    $traceParent = $this->telemetry->span('request', fn () => $this->telemetry->traceParent());

    $this->telemetry->span('unrelated', fn () => $this->telemetry->span('event', fn () => null, parent: $traceParent));

    expect($traceParent)->toMatch('/^00-[0-9a-f]{32}-[0-9a-f]{16}-0[13]$/')
        ->and($spans[1]->getName())->toBe('event')
        ->and($spans[1]->getTraceId())->toBe($spans[0]->getTraceId())
        ->and($spans[1]->getParentSpanId())->toBe($spans[0]->getSpanId());
});

it('starts a new trace when there is nothing valid to continue', function (string $parent) {
    $spans = recordSpans();

    $this->telemetry->span('unrelated', fn () => $this->telemetry->span('event', fn () => null, parent: $parent));

    expect($spans[0]->getParentContext()->isValid())->toBeFalse()
        ->and($spans[0]->getTraceId())->not->toBe($spans[1]->getTraceId());
})->with(['none' => '', 'malformed' => "00-xyz-1-01\n", 'all zeros' => '00-'.str_repeat('0', 32).'-'.str_repeat('0', 16).'-01']);

it('does nothing while telemetry is off', function () {
    expect($this->telemetry->span('work', fn () => 'done'))->toBe('done')
        ->and($this->telemetry->span('work', fn () => $this->telemetry->traceParent()))->toBeNull();

    $this->telemetry->gauge('keystone_test', 1);
    $this->telemetry->flush();
});

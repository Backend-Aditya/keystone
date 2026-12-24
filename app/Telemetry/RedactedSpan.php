<?php

namespace App\Telemetry;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Event;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\Link;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SDK\Trace\StatusDataInterface;

final readonly class RedactedSpan implements SpanDataInterface
{
    public function __construct(private SpanDataInterface $span, private Redactor $redactor) {}

    public function getName(): string
    {
        return $this->redactor->text($this->span->getName());
    }

    /**
     * @return AttributesInterface<array-key, mixed>
     */
    public function getAttributes(): AttributesInterface
    {
        return $this->redact($this->span->getAttributes());
    }

    /**
     * @return list<EventInterface>
     */
    public function getEvents(): array
    {
        return array_map(
            fn (EventInterface $event) => new Event($this->redactor->text($event->getName()), $event->getEpochNanos(), $this->redact($event->getAttributes())),
            $this->span->getEvents(),
        );
    }

    /**
     * @return list<LinkInterface>
     */
    public function getLinks(): array
    {
        return array_map(
            fn (LinkInterface $link) => new Link($link->getSpanContext(), $this->redact($link->getAttributes())),
            $this->span->getLinks(),
        );
    }

    public function getStatus(): StatusDataInterface
    {
        $status = $this->span->getStatus();

        // Only an error has a description.
        return $status->getCode() === StatusCode::STATUS_ERROR
            ? StatusData::create(StatusCode::STATUS_ERROR, $this->redactor->text($status->getDescription()))
            : $status;
    }

    public function getKind(): int
    {
        return $this->span->getKind();
    }

    public function getContext(): SpanContextInterface
    {
        return $this->span->getContext();
    }

    public function getParentContext(): SpanContextInterface
    {
        return $this->span->getParentContext();
    }

    public function getTraceId(): string
    {
        return $this->span->getTraceId();
    }

    public function getSpanId(): string
    {
        return $this->span->getSpanId();
    }

    public function getParentSpanId(): string
    {
        return $this->span->getParentSpanId();
    }

    public function getStartEpochNanos(): int
    {
        return $this->span->getStartEpochNanos();
    }

    public function getEndEpochNanos(): int
    {
        return $this->span->getEndEpochNanos();
    }

    public function hasEnded(): bool
    {
        return $this->span->hasEnded();
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface
    {
        return $this->span->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo
    {
        return $this->span->getResource();
    }

    public function getTotalDroppedEvents(): int
    {
        return $this->span->getTotalDroppedEvents();
    }

    public function getTotalDroppedLinks(): int
    {
        return $this->span->getTotalDroppedLinks();
    }

    /**
     * @param  AttributesInterface<array-key, mixed>  $attributes
     * @return AttributesInterface<array-key, mixed>
     */
    private function redact(AttributesInterface $attributes): AttributesInterface
    {
        return Attributes::create($this->redactor->attributes($attributes->toArray()));
    }
}

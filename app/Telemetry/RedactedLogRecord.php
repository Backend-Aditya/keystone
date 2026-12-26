<?php

namespace App\Telemetry;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Resource\ResourceInfo;

/**
 * Exporters accept only this class, not an interface. Everything it inherits is overridden.
 */
final class RedactedLogRecord extends ReadableLogRecord
{
    public function __construct(private readonly ReadableLogRecord $record, private readonly Redactor $redactor) {}

    public function __clone(): void {}

    public function getBody(): mixed
    {
        return $this->redactor->attributes(['body' => $this->record->getBody()])['body'];
    }

    /**
     * @return AttributesInterface<array-key, mixed>
     */
    public function getAttributes(): AttributesInterface
    {
        return Attributes::create($this->redactor->attributes($this->record->getAttributes()->toArray()));
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface
    {
        return $this->record->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo
    {
        return $this->record->getResource();
    }

    public function getTimestamp(): ?int
    {
        return $this->record->getTimestamp();
    }

    public function getObservedTimestamp(): ?int
    {
        return $this->record->getObservedTimestamp();
    }

    public function getContext(): ?ContextInterface
    {
        return $this->record->getContext();
    }

    public function getSpanContext(): ?SpanContextInterface
    {
        return $this->record->getSpanContext();
    }

    public function getSeverityNumber(): ?int
    {
        return $this->record->getSeverityNumber();
    }

    public function getSeverityText(): ?string
    {
        return $this->record->getSeverityText();
    }

    public function getEventName(): ?string
    {
        return $this->record->getEventName();
    }
}

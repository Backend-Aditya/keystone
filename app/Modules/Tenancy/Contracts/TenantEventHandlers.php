<?php

namespace App\Modules\Tenancy\Contracts;

use InvalidArgumentException;

/**
 * The consumers of tenant events. Modules register theirs when the application boots.
 */
final class TenantEventHandlers
{
    /** @var array<string, string> */
    private array $handlers = [];

    /**
     * @param  string  $consumer  names the Kafka consumer group and the processed events, so never change it
     * @param  string  $handler  the class of a TenantEventHandler
     */
    public function register(string $consumer, string $handler): void
    {
        $this->handlers[$consumer] = $handler;
    }

    /**
     * @return list<string>
     */
    public function consumers(): array
    {
        return array_keys($this->handlers);
    }

    /**
     * @throws InvalidArgumentException when the consumer is unknown
     */
    public function for(string $consumer): TenantEventHandler
    {
        $handler = app($this->handlers[$consumer] ?? throw new InvalidArgumentException("Unknown consumer [{$consumer}]."));

        return $handler instanceof TenantEventHandler
            ? $handler
            : throw new InvalidArgumentException("The handler of [{$consumer}] is not a TenantEventHandler.");
    }
}

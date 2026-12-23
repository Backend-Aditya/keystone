<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Something that happened in a tenant, as it is stored in the outbox and sent through Kafka.
 */
final readonly class TenantEvent
{
    private const int VERSION = 1;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public string $id,
        public TenantEventType $type,
        public string $tenantId,
        public CarbonImmutable $occurredAt,
        public Principal $actor,
        public string $subjectId,
        public array $data,
    ) {}

    /**
     * @param  array<array-key, mixed>  $payload
     *
     * @throws InvalidArgumentException when the payload is not a valid event
     */
    public static function fromArray(array $payload): self
    {
        try {
            $event = new self(
                $payload['id'],
                TenantEventType::from($payload['type']),
                $payload['tenant_id'],
                CarbonImmutable::parse($payload['occurred_at']),
                new Principal(PrincipalType::from($payload['actor']['type']), $payload['actor']['id']),
                $payload['subject_id'],
                $payload['data'],
            );
        } catch (Throwable $e) {
            throw new InvalidArgumentException("Invalid tenant event: {$e->getMessage()}", previous: $e);
        }

        if ($payload['version'] !== self::VERSION || ! Str::isUuid($event->id) || ! Str::isUuid($event->tenantId)) {
            throw new InvalidArgumentException('Invalid tenant event: unsupported version or malformed id.');
        }

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'version' => self::VERSION,
            'tenant_id' => $this->tenantId,
            'occurred_at' => $this->occurredAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'actor' => ['type' => $this->actor->type->value, 'id' => $this->actor->id],
            'subject_id' => $this->subjectId,
            'data' => $this->data,
        ];
    }
}

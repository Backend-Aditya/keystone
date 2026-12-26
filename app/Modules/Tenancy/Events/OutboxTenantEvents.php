<?php

namespace App\Modules\Tenancy\Events;

use App\Modules\Identity\Contracts\Principal;
use App\Modules\Tenancy\Contracts\TenantCache;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Telemetry\Telemetry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class OutboxTenantEvents implements TenantEvents
{
    public function __construct(private TenantContext $context, private TenantCache $cache, private Telemetry $telemetry) {}

    public function record(TenantEventType $type, string $subjectId, array $data, Principal $actor): void
    {
        $event = new TenantEvent(
            (string) Str::uuid7(),
            $type,
            $this->context->requireId(),
            CarbonImmutable::now(),
            $actor,
            $subjectId,
            $data,
        );

        DB::table('outbox')->insert([
            'event_id' => $event->id,
            'tenant_id' => $event->tenantId,
            'type' => $type->value,
            'payload' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
            'trace_context' => $this->telemetry->traceParent(),
        ]);

        $this->cache->forgetAfterCommit();
    }
}

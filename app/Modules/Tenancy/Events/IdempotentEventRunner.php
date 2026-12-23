<?php

namespace App\Modules\Tenancy\Events;

use App\Modules\Tenancy\Contracts\OutlivesTenant;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventHandlers;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Applies each event once per consumer, although Kafka may deliver it many times.
 */
final readonly class IdempotentEventRunner
{
    public function __construct(private TenantContext $context, private TenantEventHandlers $handlers) {}

    /**
     * @return bool false when the event was skipped, because it was already processed or its tenant is gone
     */
    public function run(string $consumer, TenantEvent $event): bool
    {
        $handler = $this->handlers->for($consumer);

        if ($handler instanceof OutlivesTenant) {
            $this->context->run($event->tenantId, fn () => $handler->handle($event));

            return true;
        }

        return $this->context->run($event->tenantId, function () use ($consumer, $event, $handler): bool {
            // The lock keeps the tenant from being deleted before this transaction ends.
            if (Tenant::query()->whereKey($event->tenantId)->lock('for key share')->first() === null) {
                return false;
            }

            $isNew = DB::table('processed_events')->insertOrIgnore([
                'consumer' => $consumer,
                'event_id' => $event->id,
                'tenant_id' => $event->tenantId,
                'processed_at' => now(),
            ]) === 1;

            if ($isNew) {
                $handler->handle($event);
            }

            return $isNew;
        });
    }
}

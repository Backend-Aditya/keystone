<?php

namespace App\Modules\Notifications\Consumers;

use App\Modules\Notifications\Models\ActivityEntry;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventHandler;

final class RecordActivity implements TenantEventHandler
{
    public function handle(TenantEvent $event): void
    {
        ActivityEntry::query()->create([
            'event_id' => $event->id,
            'event' => $event->type->value,
            'actor_type' => $event->actor->type->value,
            'actor_id' => $event->actor->id,
            'subject_id' => $event->subjectId,
            'data' => $event->data,
            'occurred_at' => $event->occurredAt,
        ]);
    }
}

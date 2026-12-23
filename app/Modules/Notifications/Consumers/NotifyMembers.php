<?php

namespace App\Modules\Notifications\Consumers;

use App\Models\User;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Notifications\Models\MemberNotification;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventHandler;
use App\Modules\Tenancy\Contracts\TenantEventType;
use Illuminate\Support\Arr;

final class NotifyMembers implements TenantEventHandler
{
    public function handle(TenantEvent $event): void
    {
        match ($event->type) {
            TenantEventType::MemberAdded, TenantEventType::MemberRoleChanged => $this->notify($event),
            // Without this, someone who is added again later would find their old notifications.
            TenantEventType::MemberRemoved => MemberNotification::query()->where('user_id', $event->data['user_id'])->delete(),
            default => null,
        };
    }

    private function notify(TenantEvent $event): void
    {
        $userId = $event->data['user_id'];

        if ($event->actor->type === PrincipalType::User && $event->actor->id === (string) $userId) {
            return;
        }

        // The account may be gone by now. The lock keeps it until this transaction ends.
        if (User::query()->whereKey($userId)->lock('for key share')->first() === null) {
            return;
        }

        MemberNotification::query()->create([
            'user_id' => $userId,
            'event_id' => $event->id,
            'event' => $event->type->value,
            'data' => Arr::except($event->data, 'user_id'),
            'occurred_at' => $event->occurredAt,
        ]);
    }
}

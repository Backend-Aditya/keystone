<?php

namespace App\Modules\Notifications\Consumers;

use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventHandler;
use App\Modules\Tenancy\Contracts\TenantEventType;
use Illuminate\Support\Facades\DB;

final class CountUsage implements TenantEventHandler
{
    public function handle(TenantEvent $event): void
    {
        $change = match ($event->type) {
            TenantEventType::MemberAdded => ['members', 1],
            TenantEventType::MemberRemoved => ['members', -1],
            TenantEventType::WorkspaceCreated => ['workspaces', 1],
            TenantEventType::WorkspaceDeleted => ['workspaces', -1],
            TenantEventType::ApiClientCreated => ['api_clients', 1],
            TenantEventType::ApiClientRevoked => ['api_clients', -1],
            default => null,
        };

        if ($change === null) {
            return;
        }

        [$column, $difference] = $change;

        DB::table('tenant_usage')->upsert(
            ['tenant_id' => $event->tenantId, $column => $difference],
            ['tenant_id'],
            [$column => DB::raw("tenant_usage.{$column} + excluded.{$column}")],
        );
    }
}

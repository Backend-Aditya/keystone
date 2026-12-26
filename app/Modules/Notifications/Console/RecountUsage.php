<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Consumers\CountUsage;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEventType;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('usage:recount')]
#[Description('Count again what each tenant has. Safe while the app runs, and to repeat after an interruption')]
class RecountUsage extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TenantContext $context): int
    {
        $count = 0;

        // Only the relay role can see across tenants, and only their ids.
        foreach (DB::connection('pgsql_relay')->table('tenants')->select('id')->lazyById(500) as $tenant) {
            $context->run($tenant->id, fn () => $this->recount($tenant->id));
            $count++;
        }

        $this->components->info("Counted the usage of {$count} tenants.");

        return self::SUCCESS;
    }

    private function recount(string $tenantId): void
    {
        // A consumer holds a shared lock on the tenant while it applies an event, so none is half done now.
        if (DB::selectOne('select 1 from tenants where id = ? for update', [$tenantId]) === null) {
            return;
        }

        // One statement, because it sees one moment: a change and its event are both visible, or neither is.
        $now = DB::selectOne(<<<'SQL'
            select
                (select count(*) from memberships) as members,
                (select count(*) from workspaces) as workspaces,
                (select count(*) from api_clients where revoked_at is null) as api_clients,
                (select json_agg(type) from outbox where not exists (
                    select 1 from processed_events
                    where processed_events.event_id = outbox.event_id and consumer = 'usage'
                )) as waiting
            SQL);
        $usage = ['members' => $now->members, 'workspaces' => $now->workspaces, 'api_clients' => $now->api_clients];

        // Their consumer will still count these.
        foreach (json_decode($now->waiting ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $type) {
            $change = CountUsage::change(TenantEventType::from($type));

            if ($change !== null) {
                $usage[$change[0]] -= $change[1];
            }
        }

        DB::table('tenant_usage')->upsert(['tenant_id' => $tenantId, ...$usage], ['tenant_id'], array_keys($usage));
    }
}

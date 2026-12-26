<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    // The relay role lists the tenants, and sees only committed rows.
    DB::commit();
    $this->tenants = [createTenant(name: 'Acme'), createTenant(name: 'Globex')];
    // As before milestone 2: things exist, and no event ever counted them.
    inTenant($this->tenants[0], fn () => Workspace::factory()->count(3)->create());
    addMember($this->tenants[0], User::factory()->create());
});

afterEach(function () {
    foreach ($this->tenants as $tenant) {
        inTenant($tenant, fn () => Tenant::query()->whereKey($tenant->id)->delete());
    }

    DB::connection('pgsql_relay')->table('outbox')->delete();
    DB::table('users')->delete();
});

/**
 * @return array{members: int, workspaces: int, api_clients: int}|null
 */
function usageOf(Tenant $tenant): ?array
{
    $row = inTenant($tenant, fn () => DB::table('tenant_usage')->first(['members', 'workspaces', 'api_clients']));

    return $row === null ? null : (array) $row;
}

it('counts what each tenant has, however often it runs', function () {
    foreach (range(1, 2) as $ignored) {
        $this->artisan('usage:recount')->assertSuccessful();

        expect(usageOf($this->tenants[0]))->toBe(['members' => 2, 'workspaces' => 3, 'api_clients' => 0])
            ->and(usageOf($this->tenants[1]))->toBe(['members' => 1, 'workspaces' => 0, 'api_clients' => 0]);
    }
});

it('repairs wrong counts', function () {
    inTenant($this->tenants[0], fn () => DB::table('tenant_usage')->insert(['tenant_id' => $this->tenants[0]->id, 'members' => -4, 'workspaces' => 99]));

    $this->artisan('usage:recount')->assertSuccessful();

    expect(usageOf($this->tenants[0]))->toBe(['members' => 2, 'workspaces' => 3, 'api_clients' => 0]);
});

it('leaves events that still wait to their consumer', function () {
    [$acme] = $this->tenants;
    $actor = systemPrincipal();

    inTenant($acme, function () use ($actor) {
        $events = app(TenantEvents::class);
        $new = Workspace::factory()->count(3)->create();
        $new->each(fn (Workspace $workspace) => $events->record(TenantEventType::WorkspaceCreated, $workspace->id, [], $actor));
        $new[2]->delete();
        $events->record(TenantEventType::WorkspaceDeleted, $new[2]->id, [], $actor);
        // Changes no count.
        $events->record(TenantEventType::WorkspaceRenamed, $new[0]->id, [], $actor);
    });
    $events = array_map(TenantEvent::fromArray(...), recordedEvents($acme));
    deliver('usage', $events[0]);

    // Two more were created and one deleted, but their events still wait.
    $this->artisan('usage:recount')->assertSuccessful();
    expect(usageOf($acme)['workspaces'])->toBe(4);

    deliver('usage', ...$events);
    expect(usageOf($acme)['workspaces'])->toBe(5)
        ->and(inTenant($acme, fn () => Workspace::query()->count()))->toBe(5);
});

it('waits for a consumer that is applying an event of the tenant', function () {
    [$acme] = $this->tenants;
    $consumer = DB::connection('pgsql_owner');
    $consumer->beginTransaction();
    $consumer->select("select set_config('app.tenant_id', ?, true)", [$acme->id]);
    $consumer->select('select 1 from tenants where id = ? for key share', [$acme->id]);

    try {
        // Instead of waiting forever, fail at once: that shows that it waits for this lock.
        DB::statement("set lock_timeout = '200ms'");
        expect(fn () => $this->artisan('usage:recount')->run())->toThrow('lock timeout');
    } finally {
        $consumer->rollBack();
        DB::statement('reset lock_timeout');
    }
});

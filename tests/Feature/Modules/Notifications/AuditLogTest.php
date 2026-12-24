<?php

use App\Models\User;
use App\Modules\Notifications\Audit\AuditChain;
use App\Modules\Notifications\Models\AuditEntry;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Services\PostgresTenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}/audit-log";
});

/**
 * @return Collection<int, AuditEntry>
 */
function auditEntries(Tenant $tenant): Collection
{
    return inTenant($tenant, fn () => AuditEntry::query()->orderBy('sequence')->get());
}

it('chains each entry to the one before it', function () {
    $events = [
        tenantEvent($this->tenant, TenantEventType::TenantCreated, ['name' => 'Acmé 🎉 "quoted"/slash']),
        tenantEvent($this->tenant, TenantEventType::MemberAdded, ['z' => 1, 'a' => ['y' => 1.5, 'b' => [3, 1, 2]], 'none' => null]),
        tenantEvent($this->tenant, TenantEventType::MemberRemoved),
    ];
    deliver('audit', ...$events, ...$events);
    deliver('audit', tenantEvent(createTenant(), TenantEventType::TenantCreated));

    $entries = auditEntries($this->tenant);
    $result = inTenant($this->tenant, fn () => app(AuditChain::class)->verify());

    expect($entries->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($entries->pluck('event_id')->all())->toBe(array_column($events, 'id'))
        ->and($entries->pluck('previous_hash')->all())->toBe([str_repeat('0', 64), $entries[0]->hash, $entries[1]->hash])
        ->and($entries[1]->occurred_at->equalTo($events[1]->occurredAt))->toBeTrue()
        ->and($result->brokenAt)->toBeNull()
        ->and($result->length)->toBe(3)
        ->and($result->lastHash)->toBe($entries[2]->hash);
});

it('is still intact when verified with another session time zone', function () {
    deliver('audit', tenantEvent($this->tenant, TenantEventType::TenantCreated));

    $broken = inTenant($this->tenant, function () {
        DB::statement("set local time zone 'Asia/Kolkata'");

        return app(AuditChain::class)->verify()->brokenAt;
    });

    expect($broken)->toBeNull();
});

it('does not let the application change or remove entries', function (string $sql) {
    deliver('audit', tenantEvent($this->tenant, TenantEventType::TenantCreated));

    expect(fn () => inTenant($this->tenant, fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
})->with(['update audit_entries set sequence = 9', 'delete from audit_entries', 'truncate audit_entries']);

it('makes a second consumer of the same tenant wait', function () {
    config(['database.connections.second' => config('database.connections.pgsql')]);

    inTenant($this->tenant, function () {
        app(AuditChain::class)->append(tenantEvent($this->tenant, TenantEventType::TenantCreated));
        $event = tenantEvent($this->tenant, TenantEventType::TenantDeleted);
        DB::setDefaultConnection('second');

        try {
            expect(fn () => (new PostgresTenantContext)->run($this->tenant->id, function () use ($event) {
                DB::statement("set local lock_timeout = '200ms'");
                app(AuditChain::class)->append($event);
            }))->toThrow(QueryException::class, 'lock timeout');
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('second');
        }
    });
});

it('keeps the log, and still adds to it, after the tenant is deleted', function () {
    deliver('audit', tenantEvent($this->tenant, TenantEventType::TenantCreated));
    inTenant($this->tenant, fn () => $this->tenant->delete());
    $deleted = tenantEvent($this->tenant, TenantEventType::TenantDeleted, ['name' => 'Acme']);

    deliver('audit', $deleted, $deleted);

    expect(auditEntries($this->tenant)->pluck('event')->all())->toBe(['tenant.created', 'tenant.deleted'])
        ->and(inTenant($this->tenant, fn () => app(AuditChain::class)->verify()->brokenAt))->toBeNull();
});

it('refuses to work without a key', function () {
    config(['app.audit_key' => '']);

    deliver('audit', tenantEvent($this->tenant, TenantEventType::TenantCreated));
})->throws(RuntimeException::class, 'AUDIT_KEY');

it('shows owners, admins and machine clients the log, newest first', function () {
    $admin = User::factory()->create();
    addMember($this->tenant, $admin, TenantRole::Admin);
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    $credentials = createMachineClient(['audit:read']);
    inTenant($this->tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));

    $event = tenantEvent($this->tenant, TenantEventType::WorkspaceCreated, ['name' => 'Design'], userPrincipal($this->owner));
    deliver('audit', tenantEvent($this->tenant, TenantEventType::TenantCreated), $event);
    [$first, $second] = auditEntries($this->tenant)->all();

    api('GET', $this->url, userToken($this->owner, ['audit:read']))
        ->assertOk()
        ->assertJsonPath('data.*.attributes.sequence', [2, 1])
        ->assertJsonPath('data.0.type', 'audit_entries')
        ->assertJsonPath('data.0.attributes', [
            'sequence' => 2,
            'event_id' => $event->id,
            'event' => 'workspace.created',
            'actor' => ['type' => 'user', 'id' => (string) $this->owner->id],
            'subject_id' => $event->subjectId,
            'data' => ['name' => 'Design'],
            'occurred_at' => $event->occurredAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'previous_hash' => $first->hash,
            'hash' => $second->hash,
        ]);
    api('GET', $this->url, userToken($admin, ['audit:read']))->assertOk();
    api('GET', $this->url, machineToken($credentials, ['audit:read']))->assertOk();
    api('GET', $this->url, userToken($member, ['audit:read']))->assertForbidden();
    api('GET', $this->url, userToken($this->owner, ['activity:read']))->assertForbidden();
});

<?php

use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('forces row-level security on every table with a tenant_id column', function () {
    $unprotected = DB::select(<<<'SQL'
        select c.relname from pg_class c
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        join pg_attribute a on a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped
        where c.relkind in ('r', 'p') and not (c.relrowsecurity and c.relforcerowsecurity
            and exists (select 1 from pg_policy p where p.polrelid = c.oid))
        SQL);

    expect($unprotected)->toBe([]);
});

it('returns no rows when no tenant is set', function () {
    $tenant = createTenant();
    inTenant($tenant, fn () => ApiClient::factory()->create());

    expect(Tenant::count())->toBe(0)
        ->and(Membership::count())->toBe(0)
        ->and(ApiClient::count())->toBe(0);
});

it('reads only the current tenant\'s rows', function () {
    $tenant = createTenant();
    createTenant();

    expect(inTenant($tenant, fn () => Tenant::pluck('id')->all()))->toBe([$tenant->id]);
});

it('cannot update or delete another tenant\'s rows', function () {
    $tenant = createTenant();
    $other = createTenant(name: 'Other');

    $affected = inTenant($tenant, fn () => [
        DB::update('update tenants set name = ? where id = ?', ['Hacked', $other->id]),
        DB::delete('delete from memberships where tenant_id = ?', [$other->id]),
    ]);

    expect($affected)->toBe([0, 0]);

    inTenant($other, function () use ($other) {
        expect($other->fresh()->name)->toBe('Other')
            ->and(Membership::count())->toBe(1);
    });
});

it('cannot insert a row for another tenant', function () {
    $tenant = createTenant();
    $other = createTenant();

    $insert = fn () => inTenant($tenant, fn () => DB::table('api_clients')->insert([
        'id' => (string) Str::uuid7(),
        'tenant_id' => $other->id,
        'oauth_client_id' => (string) Str::uuid7(),
        'name' => 'Intruder',
    ]));

    expect($insert)->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('42501'));
});

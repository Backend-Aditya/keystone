<?php

use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

beforeEach(function () {
    // The owner's and the relay's connections see only committed rows. Leave the test's transaction, and clean up by hand.
    DB::commit();
    $this->tenants = [Str::uuid7()->toString(), Str::uuid7()->toString()];

    // These tenants were never stored, so the log treats them as deleted ones.
    foreach ($this->tenants as $id) {
        foreach (['first', 'second', 'third'] as $name) {
            deliver('audit', tenantEvent((new Tenant)->forceFill(['id' => $id]), TenantEventType::WorkspaceCreated, ['name' => $name], systemPrincipal()));
        }
    }
});

afterEach(fn () => DB::connection('pgsql_owner')->statement('truncate audit_entries'));

/**
 * Change the first tenant's log as the owner of the table, whom no permission stops.
 */
function tamper(string ...$statements): void
{
    DB::connection('pgsql_owner')->transaction(function () use ($statements) {
        DB::connection('pgsql_owner')->select("select set_config('app.tenant_id', ?, true)", [test()->tenants[0]]);

        foreach ($statements as $sql) {
            expect(DB::connection('pgsql_owner')->affectingStatement($sql))->toBe(1);
        }
    });
}

it('accepts intact logs, and states the last hash of each', function () {
    $this->artisan('audit:verify')
        ->expectsOutputToContain("{$this->tenants[0]}: 3 entries")
        ->expectsOutputToContain("{$this->tenants[1]}: 3 entries")
        ->assertSuccessful();
});

it('finds the first entry that was tampered with', function (int $brokenAt, array $statements) {
    tamper(...$statements);
    Log::spy();

    $this->artisan('audit:verify')
        ->expectsOutputToContain("{$this->tenants[0]}: broken at entry {$brokenAt}")
        ->expectsOutputToContain("{$this->tenants[1]}: 3 entries")
        ->assertFailed();
    $this->artisan('audit:verify', ['tenant' => $this->tenants[1]])->assertSuccessful();

    Log::shouldHaveReceived('critical')->once()->withArgs(
        fn (string $message, array $context) => $context === ['tenant_id' => $this->tenants[0], 'sequence' => $brokenAt],
    );
})->with([
    'changed data' => [2, ["update audit_entries set data = '{\"name\":\"x\"}' where sequence = 2"]],
    'changed actor' => [2, ["update audit_entries set actor_id = '7' where sequence = 2"]],
    'changed time' => [2, ["update audit_entries set occurred_at = occurred_at + interval '1 microsecond' where sequence = 2"]],
    'data that is not an object' => [2, ["update audit_entries set data = 'null' where sequence = 2"]],
    'data that is text' => [2, ["update audit_entries set data = '\"x\"' where sequence = 2"]],
    'data with a number too large for PHP' => [2, ["update audit_entries set data = '{\"n\": 1e999}' where sequence = 2"]],
    'time without end' => [2, ["update audit_entries set occurred_at = 'infinity' where sequence = 2"]],
    'unknown event name' => [2, ["update audit_entries set event = 'x' where sequence = 2"]],
    'removed entry' => [3, ['delete from audit_entries where sequence = 2']],
    'removed first entry' => [2, ['delete from audit_entries where sequence = 1']],
    'swapped entries' => [1, [
        'update audit_entries set sequence = 9 where sequence = 1',
        'update audit_entries set sequence = 1 where sequence = 2',
        'update audit_entries set sequence = 2 where sequence = 9',
    ]],
    'removed entry, with the rest renumbered and relinked' => [2, [
        'update audit_entries set previous_hash = (select previous_hash from audit_entries where sequence = 2) where sequence = 3',
        'delete from audit_entries where sequence = 2',
        'update audit_entries set sequence = 2 where sequence = 3',
    ]],
]);

it('notices the log of another tenant in place of its own', function () {
    $owner = DB::connection('pgsql_owner');

    // Row-level security is off for a moment, as it is for a superuser.
    $owner->transaction(function () use ($owner) {
        $owner->statement('alter table audit_entries no force row level security');
        $owner->delete('delete from audit_entries where tenant_id = ?', [$this->tenants[0]]);
        $owner->update('update audit_entries set tenant_id = ?', [$this->tenants[0]]);
        $owner->statement('alter table audit_entries force row level security');
    });

    $this->artisan('audit:verify')->expectsOutputToContain('broken at entry 1')->assertFailed();
});

it('notices an older signed entry in place of a newer one', function () {
    $write = fn (string $name) => deliver('audit', tenantEvent(
        (new Tenant)->forceFill(['id' => $this->tenants[0]]),
        TenantEventType::WorkspaceCreated,
        ['name' => $name],
        systemPrincipal(),
    ));
    $owner = DB::connection('pgsql_owner');
    $owner->statement('create temporary table old_entry as select * from audit_entries limit 0');

    // Cut off the last entry, let the application write two new ones, then put the old one back and relink the next.
    tamper('insert into old_entry select * from audit_entries where sequence = 3', 'delete from audit_entries where sequence = 3');
    $write('new third');
    $write('fourth');
    tamper(
        'delete from audit_entries where sequence = 3',
        'insert into audit_entries select * from old_entry',
        'update audit_entries set previous_hash = (select hash from old_entry) where sequence = 4',
    );
    $owner->statement('drop table old_entry');

    $this->artisan('audit:verify')->expectsOutputToContain("{$this->tenants[0]}: broken at entry 4")->assertFailed();
});

it('rejects entries written with another key', function () {
    config(['app.audit_key' => 'another key']);

    $this->artisan('audit:verify', ['tenant' => $this->tenants[0]])
        ->expectsOutputToContain('broken at entry 1')
        ->assertFailed();
});

it('does not mistake a missing key for a changed log', function () {
    config(['app.audit_key' => '']);

    expect(fn () => $this->artisan('audit:verify')->run())->toThrow(RuntimeException::class, 'AUDIT_KEY');
});

it('lets the relay role see which tenants have a log, and nothing else of it', function () {
    expect(DB::connection('pgsql_relay')->table('audit_entries')->distinct()->pluck('tenant_id')->sort()->values()->all())
        ->toBe(collect($this->tenants)->sort()->values()->all())
        ->and(fn () => DB::connection('pgsql_relay')->table('audit_entries')->pluck('data'))->toThrow('permission denied');
});

it('logs the last hash of each tenant, so that a copy exists outside the database', function () {
    Log::spy();

    $this->artisan('audit:verify')->assertSuccessful();

    foreach ($this->tenants as $id) {
        $hash = inTenant((new Tenant)->forceFill(['id' => $id]), fn () => DB::table('audit_entries')->where('sequence', 3)->value('hash'));

        // In the message, because some log services drop the context.
        Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === "Audit log of {$id}: 3 entries, last hash {$hash}")->once();
    }
});

it('does not start the audit consumer without a key, which would reject every event', function () {
    config(['app.audit_key' => '', 'kafka.connections.default.brokers' => '127.0.0.1:1']);

    expect(fn () => $this->artisan('events:consume audit --stop-when-empty')->run())->toThrow(RuntimeException::class, 'AUDIT_KEY');
});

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

it('rejects entries written with another key', function () {
    config(['app.audit_key' => 'another key']);

    $this->artisan('audit:verify', ['tenant' => $this->tenants[0]])
        ->expectsOutputToContain('broken at entry 1')
        ->assertFailed();
});

it('lets the relay role see which tenants have a log, and nothing else of it', function () {
    expect(DB::connection('pgsql_relay')->table('audit_entries')->distinct()->pluck('tenant_id')->sort()->values()->all())
        ->toBe(collect($this->tenants)->sort()->values()->all())
        ->and(fn () => DB::connection('pgsql_relay')->table('audit_entries')->pluck('data'))->toThrow('permission denied');
});

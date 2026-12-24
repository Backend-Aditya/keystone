<?php

use App\Http\JsonApi\InvalidQueryParameter;
use App\Models\User;
use App\Modules\Tenancy\Contracts\ReportReads;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

beforeEach(function () {
    // Only committed rows reach the replica. Leave the test's transaction, and clean up by hand.
    DB::commit();
    config(['database.connections.pgsql_replica.host' => '127.0.0.1']);
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->other = createTenant($this->owner, 'Globex');
    $this->token = userToken($this->owner, Passport::scopeIds());
});

afterEach(function () {
    foreach ([$this->tenant, $this->other] as $tenant) {
        inTenant($tenant, fn () => Tenant::query()->whereKey($tenant->id)->delete());
    }

    foreach (['oauth_access_tokens', 'oauth_clients', 'users'] as $table) {
        DB::table($table)->delete();
    }

    DB::connection('pgsql_owner')->statement('truncate audit_entries');
    Cache::store('file')->forget('replica-is-down');
    DB::purge('pgsql_replica');
});

/**
 * Wait until the replica has everything that was committed so far.
 */
function waitForReplica(): void
{
    $position = DB::connection('pgsql_owner')->scalar('select pg_current_wal_lsn()');
    $deadline = microtime(true) + 10;

    while (! DB::connection('pgsql_replica')->scalar('select pg_last_wal_replay_lsn() >= ?::pg_lsn', [$position])) {
        microtime(true) < $deadline || throw new RuntimeException('The replica does not follow the primary.');
        usleep(50_000);
    }
}

/**
 * @param  Closure(Connection): mixed  $read
 */
function readReport(Tenant $tenant, Closure $read): mixed
{
    return inTenant($tenant, fn () => app(ReportReads::class)->run(fn (string $connection) => $read(DB::connection($connection))));
}

it('reads the tenant\'s rows from the replica, and nobody else\'s', function () {
    deliver('activity', tenantEvent($this->tenant, TenantEventType::WorkspaceCreated), tenantEvent($this->other, TenantEventType::WorkspaceCreated));
    waitForReplica();

    [$isReplica, $tenantIds] = readReport($this->tenant, fn (Connection $connection) => [
        $connection->scalar('select pg_is_in_recovery()'),
        $connection->table('activity_entries')->pluck('tenant_id')->all(),
    ]);

    expect($isReplica)->toBeTrue()
        ->and($tenantIds)->toBe([$this->tenant->id])
        // Nothing of the tenant remains on the connection.
        ->and(DB::connection('pgsql_replica')->table('activity_entries')->count())->toBe(0)
        ->and(DB::connection('pgsql_replica')->transactionLevel())->toBe(0);
});

it('answers activity, usage and the audit log from the replica', function (string $list) {
    $event = tenantEvent($this->tenant, TenantEventType::WorkspaceCreated);
    deliver('activity', $event);
    deliver('usage', $event);
    deliver('audit', $event);
    waitForReplica();
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        if (preg_match('/from "(activity_entries|tenant_usage|audit_entries|api_usage)"/', $query->sql)) {
            $queries[] = $query->connectionName;
        }
    });

    api('GET', "/tenants/{$this->tenant->id}/{$list}", $this->token)->assertOk();

    expect(array_unique($queries))->toBe(['pgsql_replica']);
})->with(['activity', 'usage', 'audit-log']);

it('cannot write there', function () {
    DB::connection('pgsql_replica')->table('users')->delete();
})->throws(QueryException::class, 'read-only');

it('uses the primary when there is no replica', function () {
    config(['database.connections.pgsql_replica.host' => '']);

    expect(readReport($this->tenant, fn (Connection $connection) => $connection->getName()))->toBe('pgsql');
});

it('uses the primary while the replica is unreachable, and reports it', function () {
    Exceptions::fake();
    config(['database.connections.pgsql_replica.port' => 1]);
    DB::purge('pgsql_replica');
    $startedAt = microtime(true);

    api('GET', "/tenants/{$this->tenant->id}/activity", $this->token)->assertOk();

    expect(microtime(true) - $startedAt)->toBeLessThan(3.0);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(PDOException::class);
});

it('gives up quickly on a replica that accepts connections but never answers, and then leaves it alone', function () {
    Exceptions::fake();
    // The system accepts the connection, and nobody answers it. A frozen server looks the same.
    $frozen = stream_socket_server('tcp://127.0.0.1:0');
    config(['database.connections.pgsql_replica.port' => (int) Str::afterLast((string) stream_socket_get_name($frozen, false), ':')]);
    $read = function (): float {
        $startedAt = microtime(true);
        api('GET', "/tenants/{$this->tenant->id}/activity", $this->token)->assertOk();

        return microtime(true) - $startedAt;
    };

    expect($read())->toBeLessThan(3.5)
        ->and($read())->toBeLessThan(1.5);
    Exceptions::assertReportedCount(1);
});

it('keeps no connection to the replica, because one that froze would block the next request', function () {
    readReport($this->tenant, fn (Connection $connection) => $connection->scalar('select 1'));

    expect(DB::getConnections())->not->toHaveKey('pgsql_replica');
});

it('stops a slow report on the replica', function () {
    Exceptions::fake();
    $limits = [];

    readReport($this->tenant, function (Connection $connection) use (&$limits) {
        $limits[] = $connection->scalar('show statement_timeout');
    });

    expect($limits)->toBe(['5s']);
});

it('does not blame the replica for a mistake in the request', function () {
    Exceptions::fake();
    api('GET', "/tenants/{$this->tenant->id}/activity?page[size]=0", $this->token)->assertBadRequest();
    Exceptions::assertNotReported(InvalidQueryParameter::class);
    Exceptions::assertNotReported(PDOException::class);
});

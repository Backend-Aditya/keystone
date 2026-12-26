<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantPlan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Passport\Passport;

/*
 * Runs against the image, started as the README describes: one worker, 20 requests per worker, 3 seconds per request,
 * and the test database.
 */

beforeEach(function () {
    // The server sees only committed rows. Leave the test's transaction, and clean up by hand.
    DB::commit();
    $this->tenants = [];
    $this->tokens = [];

    foreach (['Acme', 'Globex'] as $name) {
        $user = User::factory()->create();
        $tenant = createTenant($user, $name);
        inTenant($tenant, fn () => $tenant->forceFill(['plan' => TenantPlan::Enterprise])->save());
        inTenant($tenant, fn () => Workspace::factory()->create(['name' => "{$name} workspace"]));
        $this->tenants[] = $tenant;
        $this->tokens[$tenant->id] = userToken($user, Passport::scopeIds());
    }
});

afterEach(function () {
    foreach ($this->tenants as $tenant) {
        inTenant($tenant, fn () => Tenant::query()->whereKey($tenant->id)->delete());
    }

    foreach (['oauth_access_tokens', 'oauth_clients', 'users'] as $table) {
        DB::table($table)->delete();
    }

    DB::connection('pgsql_relay')->table('outbox')->delete();
});

function server(Tenant $tenant, string $uri = '/workspaces'): string
{
    return env('OCTANE_URL')."/api/v1/tenants/{$tenant->id}{$uri}";
}

function readWorkspaces(Tenant $tenant): Response
{
    return Http::withToken(test()->tokens[$tenant->id])->acceptJson()->timeout(20)->get(server($tenant));
}

/**
 * How often FrankenPHP replaced a worker since it started.
 */
function workerRestarts(): int
{
    $metrics = Process::path(base_path())->run('docker compose --profile app exec -T app curl -s http://localhost:9100/metrics')->throw()->output();

    expect($metrics)->toContain('frankenphp_total_workers');

    // The counter does not exist before the first restart.
    return preg_match('/^frankenphp_worker_restarts\S* (\d+)/m', $metrics, $match) === 1 ? (int) $match[1] : 0;
}

it('answers everyone with their own data while the worker is replaced again and again', function () {
    $restarts = workerRestarts();
    $expected = [];

    $responses = Http::pool(function (Pool $pool) use (&$expected) {
        foreach (range(0, 99) as $i) {
            $tenant = $this->tenants[$i % 2];
            $expected[$i] = ["{$tenant->name} workspace"];
            $pool->as((string) $i)->withToken($this->tokens[$tenant->id])->acceptJson()->timeout(30)->get(server($tenant));
        }
    }, concurrency: 10);

    foreach ($expected as $i => $names) {
        expect($responses[$i])->toBeInstanceOf(Response::class)
            ->and($responses[$i]->status())->toBe(200)
            ->and($responses[$i]->json('data.*.attributes.name'))->toBe($names);
    }

    expect(workerRestarts() - $restarts)->toBeGreaterThanOrEqual(4);
});

it('fails at most once when its database connection is lost', function (Closure $loseConnection) {
    [$acme, $globex] = $this->tenants;
    expect(readWorkspaces($acme)->status())->toBe(200);

    $loseConnection();
    // The test's own connection is lost too.
    DB::purge();
    readWorkspaces($acme);

    expect(readWorkspaces($globex)->json('data.*.attributes.name'))->toBe(['Globex workspace'])
        ->and(readWorkspaces($acme)->json('data.*.attributes.name'))->toBe(['Acme workspace']);
})->with([
    'PostgreSQL ends it' => [function () {
        // Past PgBouncer, because it may have lent its only connection to this test. A role may end its own connections.
        $owner = config('database.connections.pgsql_owner');
        config(['database.connections.direct' => ['host' => $owner['host'], 'port' => $owner['port']] + config('database.connections.pgsql')]);

        expect(DB::connection('direct')->select('select pg_terminate_backend(pid) from pg_stat_activity where usename = current_user and datname = current_database() and pid <> pg_backend_pid()'))
            ->not->toBeEmpty();
        DB::purge('direct');
    }],
    'PgBouncer restarts' => [function () {
        Process::path(base_path())->run('docker compose restart --timeout 1 pgbouncer')->throw();
        Process::path(base_path())->run('docker compose up -d --wait --no-recreate pgbouncer')->throw();
    }],
]);

it('gives the next user their own data after a request that took too long', function () {
    [$acme, $globex] = $this->tenants;
    $workspace = inTenant($acme, fn () => Workspace::query()->firstOrFail());
    $restarts = workerRestarts();
    $lock = DB::connection('pgsql_owner');
    $lock->beginTransaction();
    $lock->select("select set_config('app.tenant_id', ?, true)", [$acme->id]);
    $lock->select('select 1 from workspaces where id = ? for update', [$workspace->id]);

    try {
        // Waits for the lock for longer than a request may take.
        $slow = rescue(fn () => Http::withToken($this->tokens[$acme->id])->acceptJson()->timeout(15)
            ->patch(server($acme, "/workspaces/{$workspace->id}"), ['name' => 'Changed']), report: false);
    } finally {
        $lock->rollBack();
    }

    expect($slow?->successful() ?? false)->toBeFalse()
        ->and(readWorkspaces($globex)->json('data.*.attributes.name'))->toBe(['Globex workspace'])
        ->and(readWorkspaces($acme)->json('data.*.attributes.name'))->toBe(['Acme workspace'])
        // The server itself kept running.
        ->and(workerRestarts())->toBeGreaterThanOrEqual($restarts);
});

it('measures the API apart from health checks, and only on the port for monitoring', function () {
    $count = function (string $server): int {
        $metrics = Process::path(base_path())->run('docker compose --profile app exec -T app curl -s http://localhost:9100/metrics')->throw()->output();
        preg_match_all('/^caddy_http_request_duration_seconds_count\{[^}]*server="'.$server.'"[^}]*\} (\d+)/m', $metrics, $matches);

        return (int) max([0, ...$matches[1]]);
    };
    readWorkspaces($this->tenants[0]);
    $before = $count('api');

    Process::path(base_path())->run('docker compose --profile app exec -T app curl -fsS http://localhost:9100/up')->throw();

    expect($before)->toBeGreaterThan(0)
        ->and($count('api'))->toBe($before);

    readWorkspaces($this->tenants[0]);

    expect($count('api'))->toBeGreaterThan($before)
        ->and(Http::get(env('OCTANE_URL').'/metrics')->status())->toBe(404);
});

it('knows only the database password it needs', function () {
    $environment = Process::path(base_path())->run('docker compose --profile app exec -T app printenv')->throw()->output();

    expect($environment)->toMatch('/^DB_PASSWORD=.+$/m')
        ->toMatch('/^DB_OWNER_PASSWORD=$/m')
        ->toMatch('/^DB_RELAY_PASSWORD=$/m');
});

/**
 * Hold a lock that a request or a worker needs, stop its container meanwhile, then release the lock.
 */
function stopWhileBlocked(string $container, Tenant $tenant, string $lockingQuery, Closure $start): void
{
    $lock = DB::connection('pgsql_owner');
    $lock->beginTransaction();

    try {
        $lock->select("select set_config('app.tenant_id', ?, true)", [$tenant->id]);
        $lock->select($lockingQuery);
        $start();
        retry(100, fn () => throw_unless(
            $lock->scalar('select count(*) from pg_locks where not granted') > 0,
            'Nothing waits for the lock.',
        ), 100);
        $stop = Process::path(base_path())->start(['docker', 'stop', '--timeout', '20', $container]);
        usleep(1_800_000);
    } finally {
        $lock->rollBack();
    }

    $stop->wait()->throw();
}

it('finishes a request before it stops', function () {
    [$acme] = $this->tenants;
    $workspace = inTenant($acme, fn () => Workspace::query()->firstOrFail());
    $container = trim(Process::path(base_path())->run('docker compose --profile app ps -q app')->throw()->output());
    $request = null;

    try {
        stopWhileBlocked($container, $acme, "select 1 from workspaces where id = '{$workspace->id}' for update", function () use (&$request, $acme, $workspace) {
            $request = Process::start(['curl', '-sS', '-w', '%{http_code}', '-X', 'PATCH', server($acme, "/workspaces/{$workspace->id}"),
                '-H', 'Authorization: Bearer '.$this->tokens[$acme->id], '-H', 'Accept: application/json', '-H', 'Content-Type: application/json', '-d', '{"name":"Changed"}']);
        });
        $response = $request->wait();

        expect($response->errorOutput())->toBe('')
            ->and($response->output())->toEndWith('200')
            ->and(inTenant($acme, fn () => $workspace->fresh()->name))->toBe('Changed');
    } finally {
        Process::path(base_path())->timeout(90)->run(['docker', 'start', $container])->throw();
        retry(60, fn () => Http::get(env('OCTANE_URL').'/up')->throw(), 500);
    }
});

it('finishes an event before a worker stops, and applies it once', function () {
    [$acme] = $this->tenants;
    $topic = testTopic();
    $compose = Process::path(base_path())->timeout(90)->env(['APP_DB_DATABASE' => config('database.connections.pgsql.database'), 'APP_EVENTS_TOPIC' => $topic]);
    config(['kafka.topics.tenant_events' => $topic]);
    deliver('usage', tenantEvent($acme, TenantEventType::WorkspaceCreated));
    $this->token = $this->tokens[$acme->id];
    Http::withToken($this->token)->acceptJson()->post(server($acme), ['name' => 'Second', 'slug' => 'second'])->throw();
    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();
    $before = inTenant($acme, fn () => DB::table('tenant_usage')->value('workspaces'));

    try {
        stopWhileBlocked('keystone-consumer-usage-1', $acme, 'select 1 from tenant_usage for update', fn () => $compose->run('docker compose --profile app up -d --no-build --no-deps consumer-usage')->throw());

        expect(trim(Process::run(['docker', 'inspect', '-f', '{{.State.ExitCode}}', 'keystone-consumer-usage-1'])->output()))->toBe('0');
        $this->artisan('events:consume usage --stop-when-empty')->assertSuccessful();
        expect(inTenant($acme, fn () => DB::table('tenant_usage')->value('workspaces')))->toBe($before + 1);
    } finally {
        $compose->run('docker compose --profile app rm --stop --force consumer-usage');
        DB::connection('pgsql_relay')->table('processed_events')->delete();
    }
});

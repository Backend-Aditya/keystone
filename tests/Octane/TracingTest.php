<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantPlan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Workspaces\Models\Workspace;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Laravel\Passport\Passport;

/*
 * Runs against the image like ServerTest, with telemetry on and sent to receiver.php inside the container.
 */

beforeEach(function () {
    DB::commit();
    $this->user = User::factory()->create();
    $this->tenant = createTenant($this->user, 'Acme');
    inTenant($this->tenant, fn () => $this->tenant->forceFill(['plan' => TenantPlan::Enterprise])->save());
    $this->token = userToken($this->user, Passport::scopeIds());
    Process::path(base_path())->run('docker compose --profile app cp tests/Octane/receiver.php app:/tmp/receiver.php')->throw();
    // Exits at once if an earlier test started it.
    inContainer('sh -c "rm -f /tmp/otlp.jsonl /tmp/otlp-hang; php /tmp/receiver.php"', '-d');
    // A failure before the receiver started makes the app pause for 30 seconds.
    retry(40, function () {
        callApi('/up');
        throw_if(receivedSpans() === [], 'The app sends no spans.');
    }, 1000);
    inContainer('rm -f /tmp/otlp.jsonl');
});

afterEach(function () {
    inContainer('rm -f /tmp/otlp-hang');
    inTenant($this->tenant, fn () => Tenant::query()->whereKey($this->tenant->id)->delete());

    foreach (['oauth_access_tokens', 'oauth_clients', 'users', 'jobs'] as $table) {
        DB::table($table)->delete();
    }

    DB::connection('pgsql_relay')->table('outbox')->delete();
});

function inContainer(string $command, string $options = ''): string
{
    return Process::path(base_path())->run("docker compose --profile app exec -T {$options} app {$command}")->throw()->output();
}

/**
 * @param  array<string, string>  $headers
 */
function callApi(string $uri, array $headers = []): Response
{
    return Http::withToken(test()->token)->withHeaders($headers)->acceptJson()->timeout(20)->get(env('OCTANE_URL').$uri);
}

function receivedText(): string
{
    return inContainer('sh -c "cat /tmp/otlp.jsonl 2>/dev/null || true"');
}

/**
 * @return list<array{traceId: string, spanId: string, parentSpanId?: string, name: string}>
 */
function receivedSpans(): array
{
    return collect(explode("\n", trim(receivedText())))
        ->flatMap(fn (string $line) => data_get(json_decode($line, true), 'resourceSpans.*.scopeSpans.*.spans.*') ?? [])
        ->values()->all();
}

/**
 * The spans of requests, once the given number has arrived.
 *
 * @return list<array{traceId: string, spanId: string, parentSpanId?: string, name: string}>
 */
function requestSpans(int $count): array
{
    return retry(20, function () use ($count) {
        $spans = array_values(array_filter(receivedSpans(), fn (array $span) => preg_match('#^(GET|PATCH) (?!/up$)#', $span['name']) === 1));
        throw_if(count($spans) < $count, 'Received '.count($spans)." of {$count} request spans.");

        return $spans;
    }, 250);
}

it('gives each request its own trace, even after one that failed', function () {
    expect(callApi('/api/v1/tenants/0197f3a2-7c1e-7a53-9d2b-1f6f0f1e2d3c')->status())->toBe(404)
        ->and(callApi("/api/v1/tenants/{$this->tenant->id}")->status())->toBe(200);

    $requests = requestSpans(2);
    $queries = array_filter(receivedSpans(), fn (array $span) => str_starts_with($span['name'], 'sql'));

    expect($requests)->toHaveCount(2)
        ->and($requests[1]['name'])->toBe('GET /api/v1/tenants/{tenant}')
        ->and($requests[0]['traceId'])->not->toBe($requests[1]['traceId'])
        ->and($requests[0]['parentSpanId'] ?? '')->toBe('')
        ->and($requests[1]['parentSpanId'] ?? '')->toBe('')
        ->and(array_column($queries, 'traceId'))->toContain($requests[1]['traceId'])
        ->and(array_diff(array_column($queries, 'traceId'), array_column($requests, 'traceId')))->toBe([]);
});

it('gives the next request its own trace after one that took too long', function () {
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create());
    $lock = DB::connection('pgsql_owner');
    $lock->beginTransaction();
    $lock->select("select set_config('app.tenant_id', ?, true)", [$this->tenant->id]);
    $lock->select('select 1 from workspaces where id = ? for update', [$workspace->id]);
    $slow = '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01';

    try {
        rescue(fn () => Http::withToken($this->token)->withHeaders(['traceparent' => $slow])->acceptJson()->timeout(15)
            ->patch(env('OCTANE_URL')."/api/v1/tenants/{$this->tenant->id}/workspaces/{$workspace->id}", ['name' => 'Changed']), report: false);
    } finally {
        $lock->rollBack();
    }

    callApi("/api/v1/tenants/{$this->tenant->id}");
    $next = collect(requestSpans(1))->firstWhere('name', 'GET /api/v1/tenants/{tenant}');

    expect($next['traceId'] ?? null)->toBeString()->not->toBe(str_repeat('a', 32))
        ->and($next['parentSpanId'] ?? '')->toBe('');
});

it('continues the trace of its caller', function () {
    callApi("/api/v1/tenants/{$this->tenant->id}", ['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01']);

    expect(requestSpans(1)[0])->toMatchArray(['traceId' => str_repeat('a', 32), 'parentSpanId' => str_repeat('b', 16)]);
});

it('sends no secret', function () {
    $reset = str_repeat('c0ffee', 11);
    callApi("/reset-password/{$reset}?email=ada%40example.com");
    callApi('/login?code=s3cret-code&state=s3cret-state');
    callApi("/api/v1/tenants/{$this->tenant->id}/workspaces?filter=s3cret-filter");
    $browser = Http::withOptions(['cookies' => new CookieJar])->withoutRedirecting()->timeout(20);
    $browser->get(env('OCTANE_URL').'/login');
    $xsrf = collect($browser->get(env('OCTANE_URL').'/login')->cookies()->toArray())->firstWhere('Name', 'XSRF-TOKEN')['Value'];
    $login = $browser->withHeaders(['X-XSRF-TOKEN' => urldecode($xsrf)])->post(env('OCTANE_URL').'/login', ['email' => $this->user->email, 'password' => 'password']);
    expect($login->header('Location'))->toEndWith('/dashboard');
    retry(20, fn () => throw_unless(str_contains(receivedText(), 'POST'), 'The login is missing.'), 250);
    requestSpans(3);
    $sent = stripslashes(urldecode(receivedText()));

    expect($sent)->toContain('/reset-password/')
        ->not->toContain($reset)
        ->not->toContain('ada@example.com')
        ->not->toContain('s3cret')
        // The key of the login limiter.
        ->not->toMatch('/\|\d+\.\d+\.\d+\.\d+/')
        ->not->toContain($this->token)
        ->not->toContain($this->user->email);
});

it('follows a queued job', function () {
    Process::path(base_path())->run('docker compose --profile app cp tests/Octane/queue-job.php app:/tmp/queue-job.php')->throw();
    inContainer('php /tmp/queue-job.php');
    inContainer('php artisan queue:work database --once');
    $job = collect(receivedSpans())->first(fn (array $span) => str_contains($span['name'], 'process'));

    expect($job)->not->toBeNull()
        ->and(collect(receivedSpans())->where('traceId', $job['traceId'])->pluck('name')->implode(' '))->toContain('request');
});

it('shows a change and all four consumers in one trace', function () {
    $workers = 'relay consumer-activity consumer-usage consumer-notifications consumer-audit';
    // The same settings as the app's container, but a topic of its own.
    $compose = Process::path(base_path())->timeout(90)->env([
        'APP_DB_DATABASE' => config('database.connections.pgsql.database'),
        'APP_EVENTS_TOPIC' => testTopic(),
        'TELEMETRY_ENABLED' => 'true',
        'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://app:4318',
    ]);

    try {
        $compose->run("docker compose --profile app up -d --no-build --no-deps {$workers}")->throw();
        Http::withToken($this->token)->withHeaders(['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01'])->acceptJson()
            ->post(env('OCTANE_URL')."/api/v1/tenants/{$this->tenant->id}/workspaces", ['name' => 'Design', 'slug' => 'design'])->throw();

        $names = retry(60, function (): array {
            $names = collect(receivedSpans())->where('traceId', str_repeat('a', 32))->pluck('name')->countBy()->all();
            throw_if(($names['process workspace.created'] ?? 0) < 4, 'Received '.json_encode($names));

            return $names;
        }, 1000);

        expect($names)->toHaveKey('POST /api/v1/tenants/{tenant}/workspaces', 1)
            ->toHaveKey('publish workspace.created', 1)
            ->toHaveKey('process workspace.created', 4);
    } finally {
        $compose->run("docker compose --profile app rm --stop --force {$workers}");
        DB::connection('pgsql_owner')->statement('truncate audit_entries');
        DB::connection('pgsql_relay')->table('processed_events')->delete();
    }
});

it('stays fast while the collector hangs', function () {
    $median = function (): float {
        $times = [];

        foreach (range(1, 60) as $ignored) {
            $started = hrtime(true);
            expect(callApi("/api/v1/tenants/{$this->tenant->id}")->status())->toBe(200);
            $times[] = (hrtime(true) - $started) / 1e6;
        }

        return collect($times)->median();
    };
    $median();
    $normal = $median();
    inContainer('touch /tmp/otlp-hang');
    $hanging = $median();

    expect($hanging - $normal)->toBeLessThan(20.0);
    // Lets the next test send again.
    inContainer('rm -f /tmp/otlp-hang');
    Sleep::for(30)->seconds();
});

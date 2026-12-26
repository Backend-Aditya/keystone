<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Telemetry\Telemetry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Junges\Kafka\Facades\Kafka;
use OpenTelemetry\SDK\Trace\SpanDataInterface;

beforeEach(function () {
    // The relay sees only committed rows. Leave the test's transaction, and clean up by hand.
    DB::commit();
    config(['kafka.topics.tenant_events' => $this->topic = testTopic(), 'kafka.topics.dead_letters' => "{$this->topic}.dlq"]);
    $this->user = User::factory()->create();
    $this->tenant = createTenant($this->user);
    DB::connection('pgsql_relay')->table('outbox')->delete();
});

afterEach(function () {
    inTenant($this->tenant, fn () => $this->tenant->delete());
    DB::connection('pgsql_relay')->table('outbox')->delete();
    DB::purge('pgsql_relay');
    DB::connection('pgsql_owner')->statement('truncate audit_entries');
    DB::table('users')->delete();
});

function recordWorkspace(string $name): void
{
    inTenant(test()->tenant, fn () => app(TenantEvents::class)->record(
        TenantEventType::WorkspaceCreated, (string) Str::uuid(), ['name' => $name, 'slug' => $name], userPrincipal(test()->user),
    ));
}

/**
 * Only the owner may change saved events, and only those of the current tenant.
 *
 * @param  array<string, mixed>  $values
 */
function changeSavedEvent(array $values): void
{
    $owner = DB::connection('pgsql_owner');
    $changed = $owner->transaction(function () use ($owner, $values): int {
        $owner->select("select set_config('app.tenant_id', ?, true)", [test()->tenant->id]);

        return $owner->table('outbox')->update($values);
    });

    expect($changed)->toBe(1);
}

/**
 * @param  ArrayObject<int, SpanDataInterface>  $spans
 * @return list<SpanDataInterface>
 */
function spansNamed(ArrayObject $spans, string $name): array
{
    return array_values(array_filter($spans->getArrayCopy(), fn (SpanDataInterface $span) => $span->getName() === $name));
}

it('shows a request, its publication and every consumer in one trace', function () {
    $spans = recordSpans();
    app(Telemetry::class)->span('request', fn () => recordWorkspace('design'));

    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();

    foreach (['activity', 'usage', 'notifications', 'audit'] as $consumer) {
        $this->artisan("events:consume {$consumer} --stop-when-empty")->assertSuccessful();
    }

    [$request] = spansNamed($spans, 'request');
    [$publish] = spansNamed($spans, 'publish workspace.created');
    $process = spansNamed($spans, 'process workspace.created');

    expect($publish->getParentSpanId())->toBe($request->getSpanId())
        ->and($publish->getTraceId())->toBe($request->getTraceId())
        ->and($process)->toHaveCount(4)
        ->and(array_map(fn (SpanDataInterface $span) => $span->getAttributes()->get('messaging.consumer.group.name'), $process))
        ->toBe(['keystone.activity', 'keystone.usage', 'keystone.notifications', 'keystone.audit']);

    foreach ($process as $span) {
        expect($span->getTraceId())->toBe($request->getTraceId())
            ->and($span->getParentSpanId())->toBe($publish->getSpanId())
            ->and($span->getAttributes()->get('messaging.system'))->toBe('kafka')
            ->and($span->getAttributes()->get('messaging.destination.name'))->toBe($this->topic)
            ->and($span->getAttributes()->get('keystone.tenant.id'))->toBe($this->tenant->id);
    }
});

it('keeps the traces of two events apart, and leaves their content alone', function () {
    $spans = recordSpans();
    $telemetry = app(Telemetry::class);
    $telemetry->span('first', fn () => recordWorkspace('first'));
    $telemetry->span('second', fn () => recordWorkspace('second'));

    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();
    $this->artisan('events:consume activity --stop-when-empty')->assertSuccessful();

    $expected = [spansNamed($spans, 'first')[0]->getTraceId(), spansNamed($spans, 'second')[0]->getTraceId()];

    expect(array_map(fn (SpanDataInterface $span) => $span->getTraceId(), spansNamed($spans, 'process workspace.created')))->toBe($expected)
        ->and($expected[0])->not->toBe($expected[1])
        ->and(array_column(kafkaMessages($this->topic), 'body'))->toBe(recordedEvents($this->tenant));
});

it('starts a new trace for an event without a usable one', function (?string $stored) {
    recordWorkspace('design');
    changeSavedEvent(['trace_context' => $stored]);
    $spans = recordSpans();

    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();
    $this->artisan('events:consume activity --stop-when-empty')->assertSuccessful();

    [$publish] = spansNamed($spans, 'publish workspace.created');
    [$process] = spansNamed($spans, 'process workspace.created');

    expect($publish->getParentContext()->isValid())->toBeFalse()
        ->and($process->getTraceId())->toBe($publish->getTraceId());
})->with(['saved before traces existed' => null, 'malformed' => 'nonsense']);

it('publishes and applies events while telemetry is off', function () {
    recordWorkspace('design');

    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();

    expect(DB::connection('pgsql_relay')->table('outbox')->value('trace_context'))->toBeNull()
        ->and(kafkaMessages($this->topic)[0]['headers'])->not->toHaveKey('traceparent');
});

it('traces nothing while there is nothing to do', function () {
    $spans = recordSpans();

    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();

    expect($spans)->toHaveCount(0);
});

it('keeps the trace of an event that is replayed', function () {
    $traceParent = '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01';
    Kafka::publishSync("{$this->topic}.dlq")->withKey($this->tenant->id)->withHeaders(['traceparent' => $traceParent, 'reason' => 'secret'])->withBody(['id' => 'x'])->send();

    $this->artisan('events:replay-dead-letters')->assertSuccessful();

    expect(kafkaMessages($this->topic)[0]['headers']['traceparent'] ?? null)->toBe($traceParent)
        ->and(kafkaMessages($this->topic)[0]['headers'])->not->toHaveKey('reason');
});

it('reports how long the oldest event waits, even while Kafka is down', function () {
    $gauges = recordGauges();
    recordWorkspace('design');
    changeSavedEvent(['created_at' => now()->subMinutes(5)]);
    config([
        'kafka.connections.default.brokers' => '127.0.0.1:1',
        'kafka.connections.default.producer.flush_timeout_ms' => 200,
        'kafka.connections.default.producer.flush_retries' => 1,
    ]);

    expect(fn () => $this->artisan('events:relay --stop-when-empty')->run())->toThrow(Exception::class);
    expect($gauges()['keystone_outbox_oldest_seconds'])->toBeGreaterThan(299)->toBeLessThan(400);

    DB::connection('pgsql_relay')->table('outbox')->delete();
    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();

    expect($gauges()['keystone_outbox_oldest_seconds'])->toEqual(0);
});

it('does not look healthy while it cannot read the outbox', function () {
    $gauges = recordGauges();
    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();
    $measuredAt = $gauges()['keystone_outbox_measured_at_seconds'];

    $this->travel(5)->minutes();
    $port = config('database.connections.pgsql_relay.port');
    config(['database.connections.pgsql_relay.port' => 1]);
    DB::purge('pgsql_relay');
    expect(fn () => $this->artisan('events:relay --stop-when-empty')->run())->toThrow(PDOException::class);
    $afterFailure = $gauges()['keystone_outbox_measured_at_seconds'] ?? $measuredAt;

    config(['database.connections.pgsql_relay.port' => $port]);
    DB::purge('pgsql_relay');
    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();

    expect($afterFailure)->toBe($measuredAt)
        ->and($gauges()['keystone_outbox_measured_at_seconds'] - $measuredAt)->toBeGreaterThanOrEqual(300);
});

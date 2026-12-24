<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventHandler;
use App\Modules\Tenancy\Contracts\TenantEventHandlers;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Events\IdempotentEventRunner;
use App\Modules\Tenancy\Models\Membership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Junges\Kafka\Events\MessageConsumed;
use Junges\Kafka\Exceptions\ConsumerException;
use Junges\Kafka\Facades\Kafka;
use RdKafka\KafkaConsumer;

beforeEach(function () {
    config([
        'kafka.topics.tenant_events' => $this->topic = testTopic(),
        'kafka.topics.dead_letters' => $this->deadLetters = "{$this->topic}.dlq",
    ]);
    $this->user = User::factory()->create();
    $this->tenant = createTenant($this->user);
    $this->consumer = 'test-'.Str::random(8);
    $this->handled = [];
    handleEventsUsing(fn (TenantEvent $event) => $this->handled[] = $event->data['name']);
});

/**
 * Register the test's consumer with the given behaviour, replacing any earlier one.
 */
function handleEventsUsing(Closure $callback): void
{
    app()->bind('test.handler', fn () => new readonly class($callback) implements TenantEventHandler
    {
        public function __construct(private Closure $callback) {}

        public function handle(TenantEvent $event): void
        {
            ($this->callback)($event);
        }
    });
    app(TenantEventHandlers::class)->register(test()->consumer, 'test.handler');
}

function workspaceEvent(string $name, ?string $tenantId = null): TenantEvent
{
    return new TenantEvent(
        (string) Str::uuid(),
        TenantEventType::WorkspaceCreated,
        $tenantId ?? test()->tenant->id,
        CarbonImmutable::now(),
        userPrincipal(test()->user),
        (string) Str::uuid(),
        ['name' => $name],
    );
}

function publishBody(mixed $body): void
{
    Kafka::publishSync(test()->topic)->withKey(test()->tenant->id)->withBody($body)->send();
}

function consumeEvents(): void
{
    test()->artisan('events:consume', ['consumer' => test()->consumer, '--stop-when-empty' => true])->run();
}

it('applies a repeated event once', function () {
    $event = workspaceEvent('first');
    $runner = app(IdempotentEventRunner::class);

    expect($runner->run($this->consumer, $event))->toBeTrue()
        ->and($runner->run($this->consumer, $event))->toBeFalse()
        ->and($this->handled)->toBe(['first']);
});

it('applies one event once per consumer', function () {
    $event = workspaceEvent('first');
    app(TenantEventHandlers::class)->register('another', 'test.handler');

    app(IdempotentEventRunner::class)->run($this->consumer, $event);
    app(IdempotentEventRunner::class)->run('another', $event);

    expect($this->handled)->toBe(['first', 'first']);
});

it('forgets an event whose handler failed, so that a retry applies it', function () {
    $event = workspaceEvent('first');
    $attempts = 0;
    handleEventsUsing(function () use (&$attempts) {
        $attempts++ > 0 || throw new RuntimeException('Failed.');
    });
    $runner = app(IdempotentEventRunner::class);

    expect(fn () => $runner->run($this->consumer, $event))->toThrow(RuntimeException::class)
        ->and($runner->run($this->consumer, $event))->toBeTrue()
        ->and($attempts)->toBe(2);
});

it('skips events of a deleted tenant', function () {
    inTenant($this->tenant, fn () => $this->tenant->delete());

    expect(app(IdempotentEventRunner::class)->run($this->consumer, workspaceEvent('late')))->toBeFalse()
        ->and($this->handled)->toBe([]);
});

it('runs the handler in the tenant of the event only', function () {
    createTenant();
    $seen = null;
    handleEventsUsing(function () use (&$seen) {
        $seen = [app(TenantContext::class)->id(), Membership::query()->pluck('tenant_id')->all()];
    });

    app(IdempotentEventRunner::class)->run($this->consumer, workspaceEvent('first'));

    expect($seen)->toBe([$this->tenant->id, [$this->tenant->id]])
        ->and(app(TenantContext::class)->id())->toBeNull();
});

it('consumes published events in order, and repeated ones once', function () {
    $first = workspaceEvent('first');
    publishBody($first->toArray());
    publishBody($first->toArray());
    publishBody(workspaceEvent('second')->toArray());

    consumeEvents();

    expect($this->handled)->toBe(['first', 'second'])
        ->and(kafkaMessages($this->deadLetters))->toBe([]);
});

it('sends an event that keeps failing to the dead letter topic and continues', function () {
    $attempts = 0;
    handleEventsUsing(function (TenantEvent $event) use (&$attempts) {
        if ($event->data['name'] === 'poison') {
            $attempts++;

            throw new RuntimeException('Failed.');
        }

        $this->handled[] = $event->data['name'];
    });
    $poison = workspaceEvent('poison');
    publishBody($poison->toArray());
    publishBody(workspaceEvent('next')->toArray());

    consumeEvents();

    expect($attempts)->toBe(4)
        ->and($this->handled)->toBe(['next'])
        ->and(array_column(kafkaMessages($this->deadLetters), 'body'))->toEqual([$poison->toArray()]);
});

it('sends messages that are not events to the dead letter topic and continues', function () {
    $event = workspaceEvent('x')->toArray();
    $invalid = [
        ['hello' => 'world'],
        'text',
        [...$event, 'type' => 'workspace.exploded'],
        [...$event, 'version' => 2],
        [...$event, 'tenant_id' => 'x'],
    ];
    array_map(publishBody(...), $invalid);
    publishBody(workspaceEvent('next')->toArray());

    consumeEvents();

    expect($this->handled)->toBe(['next'])
        ->and(array_column(kafkaMessages($this->deadLetters), 'body'))->toEqual($invalid);
});

it('stops without losing the event when the database is unreachable', function () {
    config(['database.connections.unreachable' => [...config('database.connections.pgsql'), 'port' => 1]]);
    handleEventsUsing(fn () => DB::connection('unreachable')->select('select 1'));
    publishBody(workspaceEvent('first')->toArray());

    expect(fn () => consumeEvents())->toThrow(ConsumerException::class);
    expect(kafkaMessages($this->deadLetters))->toBe([]);

    handleEventsUsing(fn (TenantEvent $event) => $this->handled[] = $event->data['name']);
    consumeEvents();

    expect($this->handled)->toBe(['first']);
});

it('refuses an unknown consumer', function () {
    $this->artisan('events:consume', ['consumer' => 'missing', '--stop-when-empty' => true])
        ->expectsOutputToContain('Unknown consumer')
        ->assertFailed();
});

it('prunes processed events only once Kafka no longer has them', function () {
    DB::commit();

    try {
        foreach ([29, 31] as $days) {
            $this->travel(-$days)->days();
            app(IdempotentEventRunner::class)->run($this->consumer, workspaceEvent("{$days} days ago"));
            $this->travelBack();
        }

        $this->artisan('events:prune')->assertSuccessful();

        $left = inTenant($this->tenant, fn () => DB::table('processed_events')->pluck('processed_at'));
        expect($left)->toHaveCount(1)
            ->and(CarbonImmutable::parse($left[0])->diffInDays())->toBeLessThan(30);
    } finally {
        inTenant($this->tenant, fn () => $this->tenant->delete());
        $this->user->delete();
    }
});

/**
 * Count the Kafka clients that have threads in this process. Only Linux can tell.
 */
function runningKafkaClients(): int
{
    $threads = array_map(fn (string $file) => trim((string) @file_get_contents($file)), glob('/proc/self/task/*/comm') ?: []);

    return count(array_keys($threads, 'rdk:main', true));
}

it('frees its Kafka clients when it stops', function (bool $crash) {
    $client = null;
    app()->afterResolving(KafkaConsumer::class, function (KafkaConsumer $resolved) use (&$client) {
        $client = WeakReference::create($resolved);
    });

    if ($crash) {
        Event::listen(MessageConsumed::class, fn (MessageConsumed $event) => throw ConsumerException::stoppedOnFailure($event->message, new RuntimeException('Crashed.')));
    }

    publishBody(workspaceEvent('first')->toArray());
    gc_collect_cycles();
    $clients = runningKafkaClients();
    rescue(fn () => consumeEvents(), report: false);
    gc_collect_cycles();

    // The threads of a client that remains crash PHP, when it unloads the extension at exit.
    expect($this->handled)->toBe(['first'])
        ->and($client)->toBeInstanceOf(WeakReference::class)
        ->and($client?->get())->toBeNull()
        ->and(runningKafkaClients())->toBe($clients);
})->with(['done' => false, 'crashed' => true]);

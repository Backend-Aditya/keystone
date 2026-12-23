<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Events\OutboxRelay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    // The relay has its own connection, which sees only committed rows. Leave the test's transaction, and clean up by hand.
    DB::commit();
    config(['kafka.topics.tenant_events' => $this->topic = 'test.'.Str::uuid()]);
    $this->tenantId = (string) Str::uuid();
    $this->user = new User;
    $this->user->id = 1;
});

afterEach(function () {
    relayDatabase()->table('outbox')->delete();
    DB::purge('pgsql_rival');
});

function relayDatabase()
{
    return DB::connection('pgsql_relay');
}

/**
 * Commit an event whose name identifies it.
 */
function recordEvent(string $name, ?string $tenantId = null): void
{
    app(TenantContext::class)->run($tenantId ?? test()->tenantId, fn () => app(TenantEvents::class)->record(
        TenantEventType::WorkspaceCreated,
        (string) Str::uuid(),
        ['name' => $name],
        userPrincipal(test()->user),
    ));
}

/**
 * @return list<string>
 */
function publishedNames(): array
{
    return array_column(array_column(array_column(kafkaMessages(test()->topic), 'body'), 'data'), 'name');
}

/**
 * @return list<string>
 */
function pendingNames(): array
{
    return savedNames(fn ($query) => $query->whereNull('published_at'));
}

/**
 * @return list<string>
 */
function savedNames(?Closure $filter = null): array
{
    return relayDatabase()->table('outbox')
        ->tap($filter ?? fn () => null)
        ->orderBy('id')
        ->selectRaw("payload->'data'->>'name' as name")
        ->pluck('name')
        ->all();
}

it('publishes events of every tenant in order, with the tenant id as key', function () {
    $otherTenantId = (string) Str::uuid();
    recordEvent('first');
    recordEvent('other', $otherTenantId);
    recordEvent('second');
    $payloads = relayDatabase()->table('outbox')->orderBy('id')->pluck('payload')->map(fn ($json) => json_decode($json, true));

    expect(app(OutboxRelay::class)->publishBatch())->toBe(3);

    $messages = collect(kafkaMessages($this->topic))->groupBy('key');
    expect($messages[$this->tenantId]->pluck('body')->all())->toEqual([$payloads[0], $payloads[2]])
        ->and($messages[$otherTenantId]->pluck('body')->all())->toEqual([$payloads[1]]);
});

it('does not publish an event again', function () {
    recordEvent('first');

    expect(app(OutboxRelay::class)->publishBatch())->toBe(1)
        ->and(app(OutboxRelay::class)->publishBatch())->toBe(0)
        ->and(publishedNames())->toBe(['first']);
});

it('publishes an event whose transaction committed after a later one', function () {
    config(['database.connections.pgsql_rival' => config('database.connections.pgsql')]);
    $rival = DB::connection('pgsql_rival');
    $rival->beginTransaction();
    $rival->select("select set_config('app.tenant_id', ?, true)", [$this->tenantId]);
    $rival->table('outbox')->insert([
        'event_id' => Str::uuid(),
        'tenant_id' => $this->tenantId,
        'type' => 'workspace.created',
        'payload' => json_encode(['data' => ['name' => 'slow']]),
    ]);
    recordEvent('fast');

    app(OutboxRelay::class)->publishBatch();
    $rival->commit();
    app(OutboxRelay::class)->publishBatch();

    expect(publishedNames())->toBe(['fast', 'slow']);
});

it('keeps the unpublished events, in order, when publishing fails halfway', function () {
    recordEvent('first');
    recordEvent($tooLarge = str_repeat('x', 2_000_000));
    recordEvent('third');

    expect(fn () => app(OutboxRelay::class)->publishBatch())->toThrow(Exception::class);

    expect(publishedNames())->toBe(['first'])
        ->and(pendingNames())->toBe([$tooLarge, 'third']);
});

it('does nothing while another relay is working', function () {
    recordEvent('first');
    config(['database.connections.pgsql_rival' => config('database.connections.pgsql_relay')]);

    DB::connection('pgsql_rival')->transaction(function ($rival) {
        $rival->select('select pg_advisory_xact_lock(?)', [OutboxRelay::LOCK]);

        expect(app(OutboxRelay::class)->publishBatch())->toBeNull();
    });

    expect(pendingNames())->toBe(['first'])
        ->and(app(OutboxRelay::class)->publishBatch())->toBe(1);
});

it('empties the outbox over several batches', function () {
    foreach (range(1, 5) as $number) {
        recordEvent("event {$number}");
    }

    $this->artisan('events:relay --stop-when-empty --batch=2')->assertSuccessful();

    expect(publishedNames())->toBe(['event 1', 'event 2', 'event 3', 'event 4', 'event 5'])
        ->and(pendingNames())->toBe([]);
});

it('prunes events published more than 7 days ago, but never unpublished ones', function () {
    recordEvent('old');
    recordEvent('recent');
    recordEvent('unpublished');
    $publishedAt = fn (string $name, $time) => relayDatabase()->table('outbox')
        ->where('payload->data->name', $name)
        ->update(['published_at' => $time]);
    $publishedAt('old', now()->subDays(8));
    $publishedAt('recent', now()->subDays(6));

    $this->travel(1)->minutes();
    $this->artisan('events:prune')->assertSuccessful();

    expect(savedNames())->toBe(['recent', 'unpublished']);
});

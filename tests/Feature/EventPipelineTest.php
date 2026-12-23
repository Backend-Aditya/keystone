<?php

use App\Models\User;
use App\Modules\Notifications\Audit\AuditChain;
use App\Modules\Notifications\Models\ActivityEntry;
use App\Modules\Notifications\Models\AuditEntry;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Junges\Kafka\Events\MessageConsumed;
use Junges\Kafka\Exceptions\ConsumerException;
use Laravel\Passport\Passport;

beforeEach(function () {
    // The relay sees only committed rows. Leave the test's transaction, and clean up by hand.
    DB::commit();
    $topic = 'test.'.Str::uuid();
    config(['kafka.topics.tenant_events' => $topic, 'kafka.topics.dead_letters' => "{$topic}.dlq"]);
    $this->topic = $topic;
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->token = userToken($this->owner, Passport::scopeIds());
    $this->tenants = [];
});

afterEach(function () {
    foreach ($this->tenants as $tenant) {
        inTenant($tenant, fn () => $tenant->delete());
    }

    DB::purge('pgsql_relay');
    DB::connection('pgsql_relay')->table('outbox')->delete();
    DB::connection('pgsql_owner')->statement('truncate audit_entries');
    DB::table('oauth_access_tokens')->delete();
    DB::table('oauth_clients')->delete();
    DB::table('users')->delete();
});

/**
 * Create a tenant and change it through the API. This records 11 events.
 */
function useTenant(string $name): Tenant
{
    $write = fn (string $method, string $uri, array $data = []) => api($method, $uri, test()->token, $data)->assertSuccessful();

    $id = $write('POST', '/tenants', ['name' => $name])->json('data.id');
    $tenant = (new Tenant)->forceFill(['id' => $id]);
    $tenant->exists = true;
    test()->tenants = [...test()->tenants, $tenant];
    $url = "/tenants/{$id}";

    $member = $write('POST', "{$url}/members", ['email' => test()->member->email, 'role' => 'member'])->json('data.id');
    $write('PATCH', "{$url}/members/{$member}", ['role' => 'admin']);
    $workspaces = array_map(
        fn (string $slug) => $write('POST', "{$url}/workspaces", ['name' => "{$name} {$slug}", 'slug' => $slug])->json('data.id'),
        ['design', 'ops', 'sales'],
    );
    $write('PATCH', "{$url}/workspaces/{$workspaces[0]}", ['name' => "{$name} brand"]);
    $write('DELETE', "{$url}/workspaces/{$workspaces[1]}");
    $client = $write('POST', "{$url}/api-clients", ['name' => $name, 'scopes' => ['tenants:read']])->json('data.id');
    $write('DELETE', "{$url}/api-clients/{$client}");

    return $tenant;
}

/**
 * Crash the relay after it published a batch, and before it marks the batch as published.
 */
function crashRelay(): void
{
    DB::connection('pgsql_relay')->beforeExecuting(function (string $query) {
        str_starts_with($query, 'update "outbox"') && throw new RuntimeException('The relay crashed.');
    });

    expect(fn () => test()->artisan('events:relay --stop-when-empty')->run())->toThrow(RuntimeException::class, 'The relay crashed.');
    DB::purge('pgsql_relay');
}

/**
 * Crash a consumer after its fifth database commit, and before it commits the Kafka offset.
 */
function crashConsumer(string $consumer): void
{
    $consumed = 0;
    Event::listen(MessageConsumed::class, function (MessageConsumed $event) use (&$consumed) {
        ++$consumed === 5 && throw ConsumerException::stoppedOnFailure($event->message, new RuntimeException('The consumer crashed.'));
    });

    expect(fn () => test()->artisan("events:consume {$consumer} --stop-when-empty")->run())->toThrow(ConsumerException::class);
    Event::forget(MessageConsumed::class);
}

it('loses and repeats nothing when the relay and the consumers crash', function () {
    $tenants = [useTenant('Acme'), useTenant('Globex')];

    crashRelay();
    $this->artisan('events:relay --stop-when-empty')->assertSuccessful();

    foreach (['activity', 'usage', 'notifications', 'audit'] as $consumer) {
        crashConsumer($consumer);
        $this->artisan("events:consume {$consumer} --stop-when-empty")->assertSuccessful();
    }

    // The crash really made Kafka hold every event twice.
    expect(kafkaMessages($this->topic))->toHaveCount(44)
        ->and(kafkaMessages("{$this->topic}.dlq"))->toBe([]);

    foreach ($tenants as $tenant) {
        $recorded = array_column(recordedEvents($tenant), 'id');
        $applied = inTenant($tenant, fn () => ActivityEntry::query()->orderBy('id')->pluck('event_id')->all());

        $audited = inTenant($tenant, fn () => AuditEntry::query()->orderBy('sequence')->pluck('event_id')->all());

        expect($recorded)->toHaveCount(11)
            ->and($applied)->toBe($recorded)
            ->and($audited)->toBe($recorded)
            ->and(inTenant($tenant, fn () => app(AuditChain::class)->verify()->brokenAt))->toBeNull();

        api('GET', "/tenants/{$tenant->id}/usage", $this->token)
            ->assertJsonPath('data.attributes', ['members' => 2, 'workspaces' => 2, 'api_clients' => 0, 'api_requests' => ['today' => 0, 'this_month' => 0]]);
        api('GET', "/tenants/{$tenant->id}/notifications", userToken($this->member, ['notifications:read']))
            ->assertJsonPath('data.*.attributes.event', ['member.role_changed', 'member.added']);
    }
});

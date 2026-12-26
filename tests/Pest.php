<?php

use App\Models\User;
use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Identity\Contracts\MachineCredentials;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Events\IdempotentEventRunner;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as InMemoryMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;
use Symfony\Component\Process\Process;
use Tests\OpenApiContract;
use Tests\RefreshTenantDatabase;
use Tests\TestCase;

// Keeps the limits and counts of this run apart from other runs. Must be set before the application starts.
$_SERVER['REDIS_PREFIX'] = 'tests:'.bin2hex(random_bytes(4)).':';

pest()->extend(TestCase::class)
    ->use(RefreshTenantDatabase::class)
    ->in('Feature', 'Octane');

/**
 * Create a tenant with one owner. Pass a user to choose the owner.
 */
function createTenant(?User $owner = null, string $name = 'Acme'): Tenant
{
    $tenant = new Tenant(['name' => $name]);
    $tenant->id = $tenant->newUniqueId();

    return inTenant($tenant, function () use ($tenant, $owner): Tenant {
        $tenant->save();
        addMember($tenant, $owner ?? User::factory()->create(), TenantRole::Owner);

        return $tenant;
    });
}

function addMember(Tenant $tenant, User $user, TenantRole $role = TenantRole::Member): Membership
{
    return inTenant($tenant, fn () => Membership::factory()->for($user)->create(['role' => $role]));
}

/**
 * Run the callback with the given tenant active.
 *
 * @template TResult
 *
 * @param  Closure(): TResult  $callback
 * @return TResult
 */
function inTenant(Tenant $tenant, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenant->id, $callback);
}

function userPrincipal(User $user): Principal
{
    return new Principal(PrincipalType::User, (string) $user->id);
}

function systemPrincipal(): Principal
{
    return new Principal(PrincipalType::System, 'console');
}

/**
 * Read the events in the tenant's outbox, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function recordedEvents(Tenant $tenant): array
{
    return inTenant($tenant, fn () => DB::table('outbox')->orderBy('id')->pluck('payload'))
        ->map(fn (string $payload) => json_decode($payload, true, flags: JSON_THROW_ON_ERROR))
        ->all();
}

/**
 * Build an event of the tenant. The actor defaults to a new user.
 *
 * @param  array<string, mixed>  $data
 */
function tenantEvent(Tenant $tenant, TenantEventType $type, array $data = [], ?Principal $actor = null, ?string $subjectId = null): TenantEvent
{
    return new TenantEvent(
        (string) Str::uuid7(),
        $type,
        $tenant->id,
        CarbonImmutable::now(),
        $actor ?? userPrincipal(User::factory()->create()),
        $subjectId ?? (string) Str::uuid7(),
        $data,
    );
}

/**
 * Let a consumer apply events, as if it had received them from Kafka.
 */
function deliver(string $consumer, TenantEvent ...$events): void
{
    foreach ($events as $event) {
        app(IdempotentEventRunner::class)->run($consumer, $event);
    }
}

/**
 * Name a Kafka topic for one test. It and its dead letter topic are deleted when the test run ends, because the local
 * broker has room for only a few hundred.
 */
function testTopic(): string
{
    static $topics = [];

    if ($topics === []) {
        register_shutdown_function(function () use (&$topics) {
            // The PHP extension cannot delete topics. Those that were never created are only reported.
            (new Process(['docker', 'compose', 'exec', '-T', 'redpanda', 'rpk', 'topic', 'delete', ...$topics], dirname(__DIR__)))->run();
        });
    }

    $topic = 'test.'.Str::uuid();
    array_push($topics, $topic, "{$topic}.dlq");

    return $topic;
}

/**
 * Read a whole Kafka topic from the start, in order within each partition.
 *
 * @return list<array{key: string|null, body: mixed, headers: array<string, string>}>
 */
function kafkaMessages(string $topic): array
{
    $conf = new Conf;
    $conf->set('metadata.broker.list', config('kafka.connections.default.brokers'));
    $conf->set('group.id', 'tests.'.Str::uuid());
    $conf->set('enable.partition.eof', 'true');

    $consumer = new KafkaConsumer($conf);
    $partitions = [];

    foreach ($consumer->getMetadata(false, $consumer->newTopic($topic), 10_000)->getTopics() as $metadata) {
        foreach ($metadata->getPartitions() as $partition) {
            $partitions[] = new TopicPartition($topic, $partition->getId(), RD_KAFKA_OFFSET_BEGINNING);
        }
    }

    $consumer->assign($partitions);
    $messages = [];
    $unfinished = count($partitions);
    $deadline = now()->addSeconds(15);

    while ($unfinished > 0) {
        $message = $consumer->consume(1000);

        match ($message->err) {
            RD_KAFKA_RESP_ERR_NO_ERROR => $messages[] = ['key' => $message->key, 'body' => json_decode($message->payload, true), 'headers' => $message->headers ?? []],
            RD_KAFKA_RESP_ERR__PARTITION_EOF => $unfinished--,
            default => $deadline->isFuture() || throw new RuntimeException("Could not read {$topic}: {$message->errstr()}"),
        };
    }

    return $messages;
}

/**
 * Issue a real access token to a user.
 *
 * @param  list<string>  $scopes
 */
function userToken(User $user, array $scopes = []): string
{
    app(ClientRepository::class)->createPersonalAccessGrantClient('Tests', 'users');

    return $user->createToken('Tests', $scopes)->accessToken;
}

/**
 * Issue a real access token to a machine client through the token endpoint.
 *
 * @param  list<string>  $scopes
 */
function machineToken(MachineCredentials $credentials, array $scopes = []): string
{
    return requestMachineToken($credentials->clientId, $credentials->secret, $scopes)
        ->assertOk()
        ->json('access_token');
}

/**
 * @param  list<string>  $scopes
 */
function requestMachineToken(string $clientId, string $secret, array $scopes = []): TestResponse
{
    startNewRequest();

    return test()->postJson('/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $clientId,
        'client_secret' => $secret,
        'scope' => implode(' ', $scopes),
    ]);
}

/**
 * Create a machine client that may request the given scopes.
 *
 * @param  list<string>  $scopes
 */
function createMachineClient(array $scopes = []): MachineCredentials
{
    return app(MachineClients::class)->create('Robot', $scopes);
}

/**
 * Expect a validation error for each field. Pass field => message to check the message too.
 *
 * @param  string|array<array-key, string>  $fields
 */
TestResponse::macro('assertInvalidFields', function (string|array $fields): TestResponse {
    /** @var TestResponse $this */
    $this->assertUnprocessable();
    $details = collect($this->json('errors'))->pluck('detail', 'source.pointer');

    foreach ((array) $fields as $field => $message) {
        $pointer = '/'.str_replace('.', '/', is_int($field) ? $message : $field);

        expect($details)->toHaveKey($pointer);

        if (! is_int($field)) {
            expect($details[$pointer])->toBe($message);
        }
    }

    return $this;
});

/**
 * Drop state that lives for one request in production but would survive between requests in a test.
 */
function startNewRequest(): void
{
    Auth::forgetGuards();
    Once::flush();
}

/**
 * Send an API request, authenticated only by the given token, and check the response against openapi.yaml.
 *
 * @param  array<string, mixed>  $data
 */
function api(string $method, string $uri, ?string $token = null, array $data = []): TestResponse
{
    startNewRequest();

    $test = $token === null ? test()->withoutToken() : test()->withToken($token);

    return tap($test->json($method, "/api/v1{$uri}", $data), OpenApiContract::assertDescribes(...));
}

/**
 * Read the policy name, the available quota and the window from the RateLimit header.
 *
 * @return array{policy: string, available: int, window: int}
 */
function rateLimit(TestResponse $response): array
{
    expect(preg_match('/^"([a-z]+)";a=(\d+);w=(\d+)$/', (string) $response->headers->get('RateLimit'), $parts))->toBe(1);

    return ['policy' => $parts[1], 'available' => (int) $parts[2], 'window' => (int) $parts[3]];
}

/**
 * Turn metrics on for the rest of the test, and return a function that reads the last value of each.
 *
 * @return Closure(): array<string, float|int>
 */
function recordGauges(): Closure
{
    $exporter = new InMemoryMetricExporter;
    $reader = new ExportingReader($exporter);
    $scope = Configurator::create()
        ->withMeterProvider(MeterProvider::builder()->addReader($reader)->build())
        ->activate();
    test()->beforeApplicationDestroyed(fn () => $scope->detach());

    return function () use ($exporter, $reader): array {
        $reader->collect();
        $values = [];

        foreach ($exporter->collect(reset: true) as $metric) {
            foreach ($metric->data->dataPoints as $point) {
                $values[$metric->name] = $point->value;
            }
        }

        return $values;
    };
}

/**
 * Turn telemetry on for the rest of the test, and collect the spans that end.
 *
 * @return ArrayObject<int, SpanDataInterface>
 */
function recordSpans(): ArrayObject
{
    $spans = new ArrayObject;
    $scope = Configurator::create()
        ->withTracerProvider(new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($spans))))
        ->withPropagator(TraceContextPropagator::getInstance())
        ->activate();
    test()->beforeApplicationDestroyed(fn () => $scope->detach());

    return $spans;
}

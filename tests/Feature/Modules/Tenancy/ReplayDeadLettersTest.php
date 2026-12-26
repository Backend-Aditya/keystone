<?php

use App\Models\User;
use App\Modules\Notifications\Models\ActivityEntry;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventHandler;
use App\Modules\Tenancy\Contracts\TenantEventHandlers;
use App\Modules\Tenancy\Contracts\TenantEventType;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Junges\Kafka\Events\MessagePublished;
use Junges\Kafka\Facades\Kafka;

beforeEach(function () {
    config([
        'kafka.topics.tenant_events' => $this->topic = testTopic(),
        'kafka.topics.dead_letters' => $this->deadLetters = "{$this->topic}.dlq",
    ]);
    $this->tenant = createTenant(User::factory()->create());
});

/**
 * @param  array<string, mixed>  $body
 */
function publishTo(string $topic, array $body): void
{
    Kafka::publishSync($topic)->withKey(test()->tenant->id)->withBody($body)->send();
}

it('gives a failed event to the consumer that missed it, and to no other', function () {
    $consumer = 'test-'.Str::random(8);
    $works = false;
    $handled = [];
    $handle = function (TenantEvent $event) use (&$works, &$handled): void {
        $works || throw new RuntimeException('A bug.');
        $handled[] = $event->id;
    };
    app()->bind('test.handler', fn () => new readonly class($handle) implements TenantEventHandler
    {
        public function __construct(private Closure $callback) {}

        public function handle(TenantEvent $event): void
        {
            ($this->callback)($event);
        }
    });
    app(TenantEventHandlers::class)->register($consumer, 'test.handler');
    $consume = fn (string $name) => $this->artisan('events:consume', ['consumer' => $name, '--stop-when-empty' => true])->assertSuccessful();

    $event = tenantEvent($this->tenant, TenantEventType::WorkspaceCreated, ['name' => 'Design é/1.0', 'size' => 1.5]);
    publishTo($this->topic, $event->toArray());
    $consume('activity');
    $consume($consumer);
    expect($handled)->toBe([]);

    $works = true;
    $this->artisan('events:replay-dead-letters')->expectsOutputToContain('Replayed 1 event')->assertSuccessful();
    $consume('activity');
    $consume($consumer);

    // Each message has an id of its own.
    [$original, $replayed] = array_map(fn (array $message) => Arr::except($message, 'headers'), kafkaMessages($this->topic));
    expect($handled)->toBe([$event->id])
        ->and(inTenant($this->tenant, fn () => ActivityEntry::query()->count()))->toBe(1)
        ->and($replayed)->toBe($original);

    $this->artisan('events:replay-dead-letters')->expectsOutputToContain('Replayed 0 events')->assertSuccessful();
});

it('replays an event once although several consumers rejected it', function () {
    foreach (['bad', 'bad', 'other', 'bad', 'bad'] as $name) {
        publishTo($this->deadLetters, ['name' => $name]);
    }

    $this->artisan('events:replay-dead-letters')->expectsOutputToContain('Replayed 2 events')->assertSuccessful();
    $this->artisan('events:replay-dead-letters')->expectsOutputToContain('Replayed 0 events')->assertSuccessful();

    expect(array_column(array_column(kafkaMessages($this->topic), 'body'), 'name'))->toBe(['bad', 'other']);
});

it('ends although every replayed event fails again at once', function () {
    foreach (range(1, 3) as $number) {
        publishTo($this->deadLetters, ['number' => $number]);
    }

    // Stands in for a consumer that runs during the replay.
    Event::listen(MessagePublished::class, function (MessagePublished $event) {
        $event->message->getTopicName() === $this->topic && publishTo($this->deadLetters, ['number' => 'again']);
    });

    $this->artisan('events:replay-dead-letters')->expectsOutputToContain('Replayed 3 events')->assertSuccessful();

    expect(kafkaMessages($this->topic))->toHaveCount(3)
        ->and(kafkaMessages($this->deadLetters))->toHaveCount(6);
});

it('loses nothing when it crashes, although it may repeat an event', function () {
    foreach (range(1, 3) as $number) {
        publishTo($this->deadLetters, ['number' => $number]);
    }

    $published = 0;
    Event::listen(MessagePublished::class, function () use (&$published) {
        ++$published === 2 && throw new RuntimeException('The replay crashed.');
    });

    expect(fn () => $this->artisan('events:replay-dead-letters')->run())->toThrow(RuntimeException::class, 'The replay crashed.');
    $this->artisan('events:replay-dead-letters')->assertSuccessful();

    expect(array_column(array_column(kafkaMessages($this->topic), 'body'), 'number'))->toBe([1, 2, 2, 3]);
});

it('has nothing to do when no event ever failed', function () {
    $this->artisan('events:replay-dead-letters')->expectsOutputToContain('Replayed 0 events')->assertSuccessful();
});

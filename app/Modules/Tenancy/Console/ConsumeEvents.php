<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventHandlers;
use App\Modules\Tenancy\Events\IdempotentEventRunner;
use App\Modules\Tenancy\Events\WeakCommitterFactory;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Database\LostConnectionDetector;
use InvalidArgumentException;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Exceptions\ConsumerException;
use Junges\Kafka\Facades\Kafka;
use Throwable;

#[Signature('events:consume {consumer : The name of a registered consumer} {--stop-when-empty : Stop once every event is consumed}')]
#[Description('Apply tenant events from Kafka')]
class ConsumeEvents extends Command
{
    private const array RETRY_AFTER_MILLISECONDS = [200, 1000, 5000];

    /**
     * Execute the console command.
     */
    public function handle(TenantEventHandlers $handlers, IdempotentEventRunner $runner): int
    {
        $consumer = $this->argument('consumer');

        if (! in_array($consumer, $handlers->consumers(), true)) {
            $this->components->error("Unknown consumer [{$consumer}]. Use one of: ".implode(', ', $handlers->consumers()));

            return self::FAILURE;
        }

        // An offset is committed only after its message was handled or reached the dead letter topic.
        Kafka::consumer([config()->string('kafka.topics.tenant_events')], "keystone.{$consumer}")
            ->withHandler(fn (ConsumerMessage $message) => $this->apply($message, $consumer, $runner))
            ->retryFailedMessages(
                count(self::RETRY_AFTER_MILLISECONDS),
                self::RETRY_AFTER_MILLISECONDS,
                fn (Throwable $e): bool => ! $e instanceof InvalidArgumentException,
            )
            ->withCommitterFactory(new WeakCommitterFactory)
            ->withDlq(config()->string('kafka.topics.dead_letters'))
            ->stopWhenEmpty((bool) $this->option('stop-when-empty'))
            ->build()
            ->consume();

        return self::SUCCESS;
    }

    /**
     * @throws ConsumerException when the database is unreachable
     */
    private function apply(ConsumerMessage $message, string $consumer, IdempotentEventRunner $runner): void
    {
        $body = $message->getBody();
        $event = TenantEvent::fromArray(is_array($body) ? $body : []);

        try {
            $runner->run($consumer, $event);
        } catch (Throwable $e) {
            // Nothing is wrong with the event, so stop without committing it. The next run starts with it again.
            throw $this->isDatabaseUnavailable($e) ? ConsumerException::stoppedOnFailure($message, $e) : $e;
        }
    }

    /**
     * SQLSTATE classes: 08 connection failure, 53 insufficient resources, 57 operator intervention.
     */
    private function isDatabaseUnavailable(Throwable $e): bool
    {
        return app(LostConnectionDetector::class)->causedByLostConnection($e)
            || preg_match('/SQLSTATE\[(08|53|57)/', $e->getMessage()) === 1;
    }
}

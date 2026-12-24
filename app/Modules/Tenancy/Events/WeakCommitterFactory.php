<?php

namespace App\Modules\Tenancy\Events;

use Junges\Kafka\Commit\Committer;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Contracts\Committer as CommitterContract;
use Junges\Kafka\Contracts\CommitterFactory;
use Junges\Kafka\Contracts\ConsumerMessage;
use LogicException;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use WeakReference;

/**
 * Lets PHP free a consumer that has stopped.
 *
 * The package's own committer holds the Kafka client, whose callbacks hold the consumer, which holds the committer.
 * PHP cannot see the callbacks, so it would never free any of them, nor stop the threads of the client.
 */
final class WeakCommitterFactory implements CommitterFactory
{
    public function make(KafkaConsumer $kafkaConsumer, Config $config): CommitterContract
    {
        return new class(WeakReference::create($kafkaConsumer)) implements CommitterContract
        {
            /**
             * @param  WeakReference<KafkaConsumer>  $client
             */
            public function __construct(private readonly WeakReference $client) {}

            public function commit(ConsumerMessage|Message|array|null $messageOrOffsets = null): void
            {
                $this->committer()->commit($messageOrOffsets);
            }

            public function commitAsync(ConsumerMessage|Message|array|null $messageOrOffsets = null): void
            {
                $this->committer()->commitAsync($messageOrOffsets);
            }

            private function committer(): Committer
            {
                return new Committer($this->client->get() ?? throw new LogicException('The consumer has stopped.'));
            }
        };
    }
}

<?php

namespace App\Modules\Tenancy\Events;

use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\Serializers\NullSerializer;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\TopicPartition;
use RuntimeException;

/**
 * Sends events from the dead letter topic through the main topic again. Consumers that already applied one skip it.
 */
final class DeadLetterReplay
{
    private const int TIMEOUT_MILLISECONDS = 10_000;

    /**
     * Replay the events that are in the dead letter topic now. One that fails again meanwhile waits for the next replay.
     *
     * @return int the number of different events sent
     */
    public function run(): int
    {
        $topic = config()->string('kafka.topics.dead_letters');
        $consumer = new KafkaConsumer($this->configuration());
        [$start, $end] = $this->unread($consumer, $topic);
        $replayed = [];

        $consumer->assign($start);

        while ($end !== []) {
            $message = $consumer->consume(self::TIMEOUT_MILLISECONDS);

            if ($message->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                throw new RuntimeException("Could not read {$topic}: {$message->errstr()}");
            }

            if ($message->offset < ($end[$message->partition] ?? 0)) {
                // Every consumer that rejected an event left a copy, but all consumers will get what is sent here.
                $event = hash('sha256', serialize([$message->key, $message->payload]));

                if (! isset($replayed[$event])) {
                    $this->publish($message);
                    $replayed[$event] = true;
                }

                // Only now may the message count as replayed. A crash before this line repeats it.
                $consumer->commit($message);
            }

            if ($message->offset + 1 >= ($end[$message->partition] ?? 0)) {
                unset($end[$message->partition]);
            }
        }

        return count($replayed);
    }

    private function publish(Message $message): void
    {
        Kafka::publishSync(config()->string('kafka.topics.tenant_events'))
            ->withSerializer(new NullSerializer)
            ->withKey($message->key)
            // The other headers only say why the event was rejected.
            ->withHeaders(is_string($message->headers['traceparent'] ?? null) ? ['traceparent' => $message->headers['traceparent']] : [])
            ->withBody($message->payload)
            ->send();
    }

    /**
     * Find where to start and where to stop in each partition that has events left to replay.
     *
     * @return array{list<TopicPartition>, array<int, int>}
     */
    private function unread(KafkaConsumer $consumer, string $topic): array
    {
        $start = [];
        $end = [];

        foreach ($consumer->getMetadata(false, $consumer->newTopic($topic), self::TIMEOUT_MILLISECONDS)->getTopics() as $metadata) {
            foreach ($metadata->getPartitions() as $partition) {
                $id = $partition->getId();
                $consumer->queryWatermarkOffsets($topic, $id, $low, $high, self::TIMEOUT_MILLISECONDS);
                [$committed] = $consumer->getCommittedOffsets([new TopicPartition($topic, $id)], self::TIMEOUT_MILLISECONDS);
                // Without a committed offset, this is a negative number.
                $next = max($low, $committed->getOffset());

                if ($next < $high) {
                    $start[] = new TopicPartition($topic, $id, $next);
                    $end[$id] = $high;
                }
            }
        }

        return [$start, $end];
    }

    private function configuration(): Conf
    {
        /** @var array{brokers: string, security_protocol: string, sasl: array{mechanism: string, username: ?string, password: ?string}} $connection */
        $connection = config()->array('kafka.connections.default');
        $configuration = new Conf;
        $configuration->set('metadata.broker.list', $connection['brokers']);
        $configuration->set('security.protocol', $connection['security_protocol']);
        $configuration->set('group.id', 'keystone.replay');
        $configuration->set('enable.auto.commit', 'false');

        if ($connection['sasl']['username'] !== null) {
            $configuration->set('sasl.mechanisms', $connection['sasl']['mechanism']);
            $configuration->set('sasl.username', $connection['sasl']['username']);
            $configuration->set('sasl.password', (string) $connection['sasl']['password']);
        }

        return $configuration;
    }
}

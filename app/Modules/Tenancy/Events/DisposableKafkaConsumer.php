<?php

namespace App\Modules\Tenancy\Events;

use RdKafka\KafkaConsumer;

/**
 * A Kafka client that does not outlive its consumer.
 *
 * The extension's close() leaves the group, but then forgets the client without destroying it. Its threads keep
 * running, and crash PHP when it unloads the extension at exit. A client that was not closed is both closed and
 * destroyed when PHP frees it, so this leaves everything to that.
 */
final class DisposableKafkaConsumer extends KafkaConsumer
{
    public function close(): void {}
}

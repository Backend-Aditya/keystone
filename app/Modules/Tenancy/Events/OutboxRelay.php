<?php

namespace App\Modules\Tenancy\Events;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Junges\Kafka\Facades\Kafka;
use Throwable;

/**
 * Publishes saved events to Kafka, at least once and in order.
 */
final class OutboxRelay
{
    /** The advisory lock that keeps a second relay from breaking the order. */
    public const int LOCK = 7_301_001;

    /**
     * Publish the oldest unpublished events.
     *
     * @return int|null the number of published events, or null while another relay is working
     *
     * @throws Throwable when an event could not be published. The ones before it stay published.
     */
    public function publishBatch(int $limit = 100): ?int
    {
        [$published, $failure] = $this->database()->transaction(function () use ($limit): array {
            if (! $this->database()->scalar('select pg_try_advisory_xact_lock(?)', [self::LOCK])) {
                return [null, null];
            }

            return $this->publish($limit);
        });

        return $failure === null ? $published : throw $failure;
    }

    /**
     * Delete events published more than the given number of days ago.
     */
    public function prune(int $days): int
    {
        return $this->database()->table('outbox')->where('published_at', '<', now()->subDays($days))->delete();
    }

    /**
     * Forget which events consumers processed more than the given number of days ago.
     */
    public function pruneProcessed(int $days): int
    {
        return $this->database()->table('processed_events')->where('processed_at', '<', now()->subDays($days))->delete();
    }

    /**
     * @return array{int, Throwable|null}
     */
    private function publish(int $limit): array
    {
        // Ids can commit out of order, so a stored position would skip events that commit late.
        $events = $this->database()->table('outbox')
            ->whereNull('published_at')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'tenant_id', 'payload']);

        $publishedIds = [];
        $failure = null;

        try {
            foreach ($events as $event) {
                Kafka::publishSync(config()->string('kafka.topics.tenant_events'))
                    ->withKey($event->tenant_id)
                    ->withBody(json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR))
                    ->send();
                $publishedIds[] = $event->id;
            }
        } catch (Throwable $e) {
            $failure = $e;
        }

        $this->database()->table('outbox')->whereIn('id', $publishedIds)->update(['published_at' => now()]);

        return [count($publishedIds), $failure];
    }

    private function database(): Connection
    {
        return DB::connection('pgsql_relay');
    }
}

<?php

namespace App\Modules\Tenancy\Metering;

use Carbon\CarbonImmutable;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;

/**
 * Counts requests in Redis: one hash per UTC day, with a field for each tenant.
 */
final class RedisRequestMeter
{
    private const int KEEP_SECONDS = 3 * 86_400;

    public function count(string $tenantId): void
    {
        $key = $this->key(CarbonImmutable::now('UTC'));

        // The first request of a tenant on a day sets the expiry. Repeating it for other tenants is harmless.
        if ((int) $this->redis()->command('hIncrBy', [$key, $tenantId, 1]) === 1) {
            $this->redis()->command('expire', [$key, self::KEEP_SECONDS]);
        }
    }

    /**
     * @return array<string, int> the day's requests so far, by tenant id
     */
    public function totals(CarbonImmutable $day): array
    {
        return array_map(intval(...), $this->redis()->command('hGetAll', [$this->key($day)]));
    }

    private function key(CarbonImmutable $day): string
    {
        return 'api-usage:'.$day->toDateString();
    }

    private function redis(): Connection
    {
        return Redis::connection('limits');
    }
}

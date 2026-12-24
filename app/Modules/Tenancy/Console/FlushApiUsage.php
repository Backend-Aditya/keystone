<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Metering\RedisRequestMeter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('usage:flush')]
#[Description('Save the API request counts from Redis to the database')]
class FlushApiUsage extends Command
{
    /**
     * Execute the console command. Earlier days are included in case the scheduler was down.
     */
    public function handle(RedisRequestMeter $meter, TenantContext $context): int
    {
        $today = CarbonImmutable::now('UTC');

        foreach (range(RedisRequestMeter::KEEP_DAYS, 0) as $daysAgo) {
            $day = $today->subDays($daysAgo);

            foreach ($meter->totals($day) as $tenantId => $requests) {
                $context->run($tenantId, fn () => $this->save($tenantId, $day, $requests));
            }

            // Yesterday may still get a request that began just before midnight.
            if ($daysAgo > 1) {
                $meter->forget($day);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Save the day's total, not the difference, so that repeating it changes nothing.
     * The lock keeps the tenant from being deleted in between. A tenant that is gone selects no row.
     */
    private function save(string $tenantId, CarbonImmutable $day, int $requests): void
    {
        DB::affectingStatement(<<<'SQL'
            INSERT INTO api_usage (tenant_id, day, requests)
            SELECT id, ?::date, ?::bigint FROM tenants WHERE id = ? FOR KEY SHARE
            ON CONFLICT (tenant_id, day) DO UPDATE SET requests = GREATEST(api_usage.requests, excluded.requests)
            SQL, [$day->toDateString(), $requests, $tenantId]);
    }
}

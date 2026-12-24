<?php

namespace App\Modules\Tenancy\Metering;

use App\Modules\Tenancy\Contracts\ApiUsage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class StoredApiUsage implements ApiUsage
{
    public function today(?string $connection = null): int
    {
        return $this->since(CarbonImmutable::now('UTC'), $connection);
    }

    public function thisMonth(?string $connection = null): int
    {
        return $this->since(CarbonImmutable::now('UTC')->startOfMonth(), $connection);
    }

    private function since(CarbonImmutable $day, ?string $connection): int
    {
        return (int) DB::connection($connection)->table('api_usage')->where('day', '>=', $day->toDateString())->sum('requests');
    }
}

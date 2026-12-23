<?php

namespace App\Modules\Tenancy\Metering;

use App\Modules\Tenancy\Contracts\ApiUsage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class StoredApiUsage implements ApiUsage
{
    public function today(): int
    {
        return $this->since(CarbonImmutable::now('UTC'));
    }

    public function thisMonth(): int
    {
        return $this->since(CarbonImmutable::now('UTC')->startOfMonth());
    }

    private function since(CarbonImmutable $day): int
    {
        return (int) DB::table('api_usage')->where('day', '>=', $day->toDateString())->sum('requests');
    }
}

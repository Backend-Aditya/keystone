<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\ApiUsage;
use App\Modules\Tenancy\Metering\RedisRequestMeter;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
});

function meterRequests(Tenant $tenant, int $requests): void
{
    foreach (range(1, $requests) as $ignored) {
        app(RedisRequestMeter::class)->count($tenant->id);
    }
}

/**
 * @return array{today: int, this_month: int}
 */
function storedUsage(Tenant $tenant): array
{
    return inTenant($tenant, fn () => [
        'today' => app(ApiUsage::class)->today(),
        'this_month' => app(ApiUsage::class)->thisMonth(),
    ]);
}

it('shows the accepted requests after a flush', function () {
    $url = "/tenants/{$this->tenant->id}/usage";
    $token = userToken($this->owner, ['usage:read']);

    foreach (range(1, 60) as $ignored) {
        $before = api('GET', $url, $token)->assertOk()->json('data.attributes.api_requests');
    }
    api('GET', $url, $token)->assertTooManyRequests();

    // Outsiders do not count either.
    api('GET', $url, userToken(User::factory()->create(), ['usage:read']))->assertNotFound();

    $this->artisan('usage:flush')->assertSuccessful();

    expect($before)->toBe(['today' => 0, 'this_month' => 0])
        ->and(storedUsage($this->tenant))->toBe(['today' => 60, 'this_month' => 60]);
});

it('can flush again without counting twice', function () {
    $other = createTenant();
    meterRequests($this->tenant, 3);
    meterRequests($other, 2);

    $this->artisan('usage:flush')->assertSuccessful();

    // As if the first flush had crashed before it reached the other tenant.
    inTenant($other, fn () => DB::table('api_usage')->delete());
    meterRequests($this->tenant, 1);

    $this->artisan('usage:flush')->assertSuccessful();
    $this->artisan('usage:flush')->assertSuccessful();

    expect(storedUsage($this->tenant)['today'])->toBe(4)
        ->and(storedUsage($other)['today'])->toBe(2);
});

it('splits days and months at midnight UTC', function () {
    $this->travelTo('2026-11-30 23:59:30 UTC');
    meterRequests($this->tenant, 2);

    $this->travelTo('2026-12-01 00:01:00 UTC');
    meterRequests($this->tenant, 1);
    $this->artisan('usage:flush')->assertSuccessful();

    expect(storedUsage($this->tenant))->toBe(['today' => 1, 'this_month' => 1])
        ->and(inTenant($this->tenant, fn () => DB::table('api_usage')->orderBy('day')->pluck('requests', 'day')->all()))
        ->toBe(['2026-11-30' => 2, '2026-12-01' => 1]);

    $this->travelTo('2026-12-02 08:00:00 UTC');

    expect(storedUsage($this->tenant))->toBe(['today' => 0, 'this_month' => 1]);
});

it('saves the days it missed while the scheduler was down', function () {
    foreach (['2026-12-04', '2026-12-05', '2026-12-06', '2026-12-10'] as $requests => $day) {
        $this->travelTo("{$day} 12:00:00 UTC");
        meterRequests($this->tenant, $requests + 1);
    }

    $this->artisan('usage:flush')->assertSuccessful();
    $this->artisan('usage:flush')->assertSuccessful();

    expect(inTenant($this->tenant, fn () => DB::table('api_usage')->orderBy('day')->pluck('requests', 'day')->all()))
        ->toBe(['2026-12-04' => 1, '2026-12-05' => 2, '2026-12-06' => 3, '2026-12-10' => 4])
        // A finished day is saved for good, so later flushes need not repeat it.
        ->and(app(RedisRequestMeter::class)->totals(CarbonImmutable::parse('2026-12-04')))->toBe([])
        ->and(Redis::connection('limits')->ttl('api-usage:2026-12-10'))->toBeGreaterThan(7 * 86_400);
});

it('keeps the stored count when Redis lost its data', function () {
    meterRequests($this->tenant, 3);
    $this->artisan('usage:flush')->assertSuccessful();

    Redis::connection('limits')->del('api-usage:'.now('UTC')->toDateString());
    meterRequests($this->tenant, 1);
    $this->artisan('usage:flush')->assertSuccessful();

    expect(storedUsage($this->tenant)['today'])->toBe(3);
});

it('skips a tenant that was deleted, and saves the others', function () {
    $deleted = createTenant();
    meterRequests($deleted, 1);
    meterRequests($this->tenant, 1);
    inTenant($deleted, fn () => $deleted->delete());

    $this->artisan('usage:flush')->assertSuccessful();

    expect(storedUsage($this->tenant)['today'])->toBe(1);
});

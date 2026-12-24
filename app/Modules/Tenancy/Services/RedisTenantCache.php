<?php

namespace App\Modules\Tenancy\Services;

use App\Modules\Tenancy\Contracts\TenantCache;
use App\Modules\Tenancy\Contracts\TenantContext;
use Closure;
use Illuminate\Cache\TaggedCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RedisException;

/**
 * Tags every value with its tenant. While Redis is down, values are read from the database.
 */
final class RedisTenantCache implements TenantCache
{
    /** Skips Redis for the rest of the request, so that the request waits for only one timeout. */
    private bool $isDown = false;

    public function __construct(private readonly TenantContext $context) {}

    public function remember(string $key, Closure $read): string
    {
        $tenantId = $this->context->requireId();
        $seconds = config()->integer('cache.tenant_seconds');

        if ($seconds === 0) {
            return $read();
        }

        $key = "{$tenantId}:{$key}";
        $value = $this->unlessDown(fn () => $this->cache($tenantId)->get($key));

        if (is_string($value)) {
            return $value;
        }

        $value = $read();
        $this->unlessDown(fn () => $this->cache($tenantId)->put($key, $value, $seconds));

        return $value;
    }

    public function forgetAfterCommit(): void
    {
        $tenantId = $this->context->requireId();

        DB::afterCommit(function () use ($tenantId): void {
            $this->unlessDown(fn () => $this->cache($tenantId)->flush());
        });
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult|null
     */
    private function unlessDown(Closure $callback): mixed
    {
        if ($this->isDown) {
            return null;
        }

        try {
            return $callback();
        } catch (RedisException $e) {
            $this->isDown = true;
            report($e);

            return null;
        }
    }

    private function cache(string $tenantId): TaggedCache
    {
        return Cache::store('tenants')->tags(["tenant:{$tenantId}"]);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Redis\Limiters\DurationLimiter;
use Illuminate\Support\Facades\Redis;
use RedisException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Allows a number of requests per minute, and states what is left in the RateLimit headers.
 *
 * The headers follow draft 12 of the IETF document "RateLimit header fields for HTTP".
 */
abstract class LimitRequests
{
    private const int WINDOW_SECONDS = 60;

    /**
     * @return array{policy: string, key: string, quota: int}
     */
    abstract protected function limit(Request $request): array;

    /**
     * Handle an incoming request. While Redis is down, requests are not limited.
     *
     * @param  Closure(Request): (Response)  $next
     *
     * @throws TooManyRequestsHttpException
     */
    public function handle(Request $request, Closure $next): Response
    {
        ['policy' => $policy, 'key' => $key, 'quota' => $quota] = $this->limit($request);

        try {
            $limiter = new DurationLimiter(Redis::connection('limits'), "requests:{$key}", $quota, self::WINDOW_SECONDS);
            $isAllowed = $limiter->acquire();

            if ($isAllowed) {
                $this->accepted($request);
            }
        } catch (RedisException $e) {
            report($e);

            return $next($request);
        }

        $window = max(1, (int) $limiter->decaysAt - time());
        $headers = [
            'RateLimit-Policy' => sprintf('"%s";q=%d;w=%d', $policy, $quota, self::WINDOW_SECONDS),
            'RateLimit' => sprintf('"%s";a=%d;w=%d', $policy, $limiter->remaining, $window),
        ];

        if (! $isAllowed) {
            throw new TooManyRequestsHttpException($window, "Try again in {$window} seconds.", headers: $headers);
        }

        $response = $next($request);
        $response->headers->add($headers);

        return $response;
    }

    /**
     * Runs once for each request within the limit, while Redis is reachable.
     */
    protected function accepted(Request $request): void
    {
        //
    }
}

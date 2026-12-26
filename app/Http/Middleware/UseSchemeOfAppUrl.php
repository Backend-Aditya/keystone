<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Treats every request as HTTPS when the app's own URL does.
 *
 * The proxies end HTTPS and call the app over HTTP, and the last of them reports only that. Links, signatures and
 * cookies must match what the browser sees.
 */
final class UseSchemeOfAppUrl
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (str_starts_with(config()->string('app.url'), 'https://')) {
            $request->server->set('HTTPS', 'on');
        }

        return $next($request);
    }
}

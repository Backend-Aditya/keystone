<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PostgreSQL text can hold neither invalid UTF-8, which fails the query, nor null characters, which cut the value short.
 */
class RejectUnstorableText
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $input = $request->input();

        array_walk_recursive($input, function (mixed $value): void {
            if (is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
                abort(400, 'The request contains invalid UTF-8 or a null character.');
            }
        });

        return $next($request);
    }
}

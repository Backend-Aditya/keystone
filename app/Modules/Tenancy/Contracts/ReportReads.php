<?php

namespace App\Modules\Tenancy\Contracts;

use Closure;

/**
 * Reads the active tenant's reports from a replica, so that they do not load the primary database.
 *
 * Use it only for data that may be a little old. Access is always checked on the primary.
 */
interface ReportReads
{
    /**
     * Give the callback the name of the connection to read from. It must return finished results, not queries or
     * models that load more later. It can run twice: again on the primary, if the replica fails.
     *
     * @template TResult
     *
     * @param  Closure(string): TResult  $read
     * @return TResult
     */
    public function run(Closure $read): mixed;
}

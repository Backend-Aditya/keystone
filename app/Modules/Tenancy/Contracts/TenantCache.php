<?php

namespace App\Modules\Tenancy\Contracts;

use Closure;

/**
 * Remembers a few often read values of the active tenant for a short time.
 *
 * Every tenant write forgets them, but a read that overlaps the write can bring an old value back until it expires.
 * So never remember who has access, and never remember what was read from a replica.
 */
interface TenantCache
{
    /**
     * Return the remembered value, or read it and remember it.
     *
     * @param  Closure(): string  $read
     */
    public function remember(string $key, Closure $read): string;

    /**
     * Forget everything about the active tenant once the current transaction is committed.
     */
    public function forgetAfterCommit(): void;
}

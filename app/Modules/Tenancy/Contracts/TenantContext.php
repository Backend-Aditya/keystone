<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Identity\Contracts\Principal;
use Closure;
use LogicException;

interface TenantContext
{
    /**
     * Run the callback in a transaction limited to one tenant.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @throws LogicException when another tenant or a principal is already active
     */
    public function run(string $tenantId, Closure $callback): mixed;

    /**
     * Run the callback in a transaction that can read only the principal's own memberships, API clients and tenants.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @throws LogicException when a tenant or a principal is already active
     */
    public function asPrincipal(Principal $principal, Closure $callback): mixed;

    public function id(): ?string;

    /**
     * @throws LogicException when no tenant is active
     */
    public function requireId(): string;
}

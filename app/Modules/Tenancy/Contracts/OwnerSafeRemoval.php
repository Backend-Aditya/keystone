<?php

namespace App\Modules\Tenancy\Contracts;

use Closure;

interface OwnerSafeRemoval
{
    /**
     * Run the callback that deletes the user, unless that would leave a tenant without an owner.
     *
     * The owners of the user's tenants stay locked until the deletion is committed.
     *
     * @param  Closure(): mixed  $delete
     * @return bool false when the user is the only owner of a tenant and the callback did not run
     */
    public function remove(int $userId, Closure $delete): bool;
}

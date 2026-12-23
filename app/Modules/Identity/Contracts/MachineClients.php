<?php

namespace App\Modules\Identity\Contracts;

use InvalidArgumentException;

interface MachineClients
{
    /**
     * Create a client that can request the given scopes and no others.
     *
     * @param  list<string>  $scopes
     *
     * @throws InvalidArgumentException when a scope is not in MachineScopes::ALL
     */
    public function create(string $name, array $scopes): MachineCredentials;

    /**
     * Revoke the client and all its tokens.
     */
    public function revoke(string $clientId): void;
}

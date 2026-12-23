<?php

namespace App\Modules\Identity\Contracts;

/**
 * Who is making an API request: a user, or a machine client.
 */
final readonly class Principal
{
    public function __construct(public PrincipalType $type, public string $id) {}
}

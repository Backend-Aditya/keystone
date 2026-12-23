<?php

namespace App\Modules\Identity\Contracts;

use SensitiveParameter;

/**
 * A new machine client's credentials. The secret is stored hashed, so this is the only time it is readable.
 */
final readonly class MachineCredentials
{
    public function __construct(public string $clientId, #[SensitiveParameter] public string $secret) {}
}

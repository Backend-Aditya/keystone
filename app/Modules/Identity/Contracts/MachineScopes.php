<?php

namespace App\Modules\Identity\Contracts;

/**
 * The scopes a machine client may hold. Managing members and credentials is reserved for users.
 */
final class MachineScopes
{
    /** @var list<string> */
    public const array ALL = [
        'tenants:read',
        'members:read',
        'workspaces:read',
        'workspaces:write',
        'activity:read',
        'audit:read',
        'usage:read',
    ];
}

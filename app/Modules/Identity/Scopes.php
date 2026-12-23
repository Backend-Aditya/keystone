<?php

namespace App\Modules\Identity;

final class Scopes
{
    /** @var array<string, string> */
    public const array ALL = [
        'tenants:read' => 'View your organisations',
        'tenants:write' => 'Create and delete organisations',
        'members:read' => 'View members',
        'members:write' => 'Add, change and remove members',
        'clients:read' => 'View API clients',
        'clients:write' => 'Create and revoke API clients',
        'workspaces:read' => 'View workspaces',
        'workspaces:write' => 'Create, change and delete workspaces',
        'activity:read' => 'View the activity of your organisations',
        'audit:read' => 'View the audit log of your organisations',
        'usage:read' => 'View the usage of your organisations',
        'notifications:read' => 'View your notifications',
        'notifications:write' => 'Mark your notifications as read',
    ];
}

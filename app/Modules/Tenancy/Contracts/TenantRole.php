<?php

namespace App\Modules\Tenancy\Contracts;

enum TenantRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';
}

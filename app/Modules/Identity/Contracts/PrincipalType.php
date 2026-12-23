<?php

namespace App\Modules\Identity\Contracts;

enum PrincipalType: string
{
    case User = 'user';
    case Client = 'client';

    /** An operator or a scheduled command. Never makes API requests. */
    case System = 'system';
}

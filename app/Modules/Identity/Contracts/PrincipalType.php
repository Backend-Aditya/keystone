<?php

namespace App\Modules\Identity\Contracts;

enum PrincipalType: string
{
    case User = 'user';
    case Client = 'client';
}

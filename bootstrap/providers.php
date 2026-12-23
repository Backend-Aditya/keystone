<?php

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Notifications\NotificationsServiceProvider;
use App\Modules\Tenancy\TenancyServiceProvider;
use App\Modules\Workspaces\WorkspacesServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    IdentityServiceProvider::class,
    TenancyServiceProvider::class,
    WorkspacesServiceProvider::class,
    NotificationsServiceProvider::class,
];

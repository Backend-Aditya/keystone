<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Identity\Services\PassportMachineClients;
use Carbon\CarbonInterval;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class IdentityServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MachineClients::class, PassportMachineClients::class);

        // Not offered. Must be set before Passport registers its routes.
        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::tokensCan(Scopes::ALL);
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
        Passport::personalAccessTokensExpireIn(CarbonInterval::days(30));
    }
}

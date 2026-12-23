<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Identity\Http\Middleware\ForceFullPageLoad;
use App\Modules\Identity\Services\PassportMachineClients;
use Carbon\CarbonInterval;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;

class IdentityServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MachineClients::class, PassportMachineClients::class);

        // Both must be set before Passport registers its routes. The device flow is not offered.
        Passport::$deviceCodeGrantEnabled = false;
        config(['passport.middleware' => [ForceFullPageLoad::class]]);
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

        $this->configureAuthorizationView();
    }

    private function configureAuthorizationView(): void
    {
        Passport::authorizationView(fn (array $parameters) => Inertia::render('oauth/authorize', [
            'client' => ['id' => $parameters['client']->getKey(), 'name' => $parameters['client']->name],
            'scopes' => array_map(
                fn (Scope $scope) => ['id' => $scope->id, 'description' => $scope->description],
                array_values($parameters['scopes']),
            ),
            'state' => $parameters['request']->input('state'),
            'authToken' => $parameters['authToken'],
            'csrfToken' => csrf_token(),
        ])->toResponse($parameters['request']));
    }
}

<?php

use App\Models\User;
use App\Modules\Identity\Contracts\MachineScopes;
use App\Modules\Identity\Scopes;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\Yaml\Yaml;
use Tests\OpenApiContract;

/**
 * @return array<string, mixed>
 */
function openApiDocument(): array
{
    return Yaml::parseFile(base_path('openapi.yaml'));
}

/**
 * @return array<string, list<string>> the scopes of each operation, such as "GET /tenants"
 */
function documentedOperations(): array
{
    return collect(openApiDocument()['paths'])
        ->flatMap(fn (array $item, string $path) => collect($item)
            ->except('parameters')
            ->mapWithKeys(fn (array $operation, string $method) => [
                strtoupper($method).' '.$path => $operation['security'][0]['oauth2'] ?? [],
            ]))
        ->sortKeys()
        ->all();
}

/**
 * @return array<string, list<string>>
 */
function registeredOperations(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route) => str_starts_with((string) $route->getName(), 'api.'))
        ->flatMap(fn (RegisteredRoute $route) => collect($route->methods())
            ->diff(['HEAD'])
            ->mapWithKeys(fn (string $method) => ["{$method} /{$route->uri()}" => collect($route->gatherMiddleware())
                ->filter(fn (mixed $middleware) => is_string($middleware) && str_starts_with($middleware, CheckToken::class.':'))
                ->flatMap(fn (string $middleware) => explode(',', explode(':', $middleware, 2)[1]))
                ->values()
                ->all()]))
        ->sortKeys()
        ->all();
}

it('describes exactly the routes that exist, with their scopes', function () {
    expect(documentedOperations())->toBe(registeredOperations());
});

it('offers every scope to users, and the machine scopes to machines', function () {
    $flows = openApiDocument()['components']['securitySchemes']['oauth2']['flows'];

    expect($flows['authorizationCode']['scopes'])->toBe(Scopes::ALL)
        ->and(array_keys($flows['clientCredentials']['scopes']))->toEqualCanonicalizing(MachineScopes::ALL);
});

it('serves the document to anyone', function () {
    $response = $this->get('/api/v1/openapi.yaml')->assertOk()->assertHeader('Content-Type', 'application/yaml');

    expect($response->baseResponse->getFile()->getRealPath())->toBe(realpath(base_path('openapi.yaml')));
});

it('notices a field that is not documented', function () {
    $user = User::factory()->create();
    $tenant = createTenant($user);
    $workspace = inTenant($tenant, fn () => Workspace::factory()->create());
    $response = api('GET', "/tenants/{$tenant->id}/workspaces/{$workspace->id}", userToken($user, ['workspaces:read']));

    $body = $response->json();
    $body['data']['attributes']['secret'] = 'x';
    $response->baseResponse->setData($body);

    expect(fn () => OpenApiContract::assertDescribes($response))->toThrow(AssertionFailedError::class, 'openapi.yaml does not match');
});

<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Tenancy\Contracts\PageFromRequest;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Http\Requests\StoreApiClientRequest;
use App\Modules\Tenancy\Http\Resources\ApiClientResource;
use App\Modules\Tenancy\Models\ApiClient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ApiClientController extends Controller
{
    public function __construct(
        private readonly MachineClients $machineClients,
        private readonly TenantEvents $events,
    ) {}

    /**
     * List the tenant's active API clients.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ApiClient::class);

        return ApiClientResource::collection(
            PageFromRequest::paginate($request, ApiClient::query()->whereNull('revoked_at')),
        );
    }

    /**
     * Create an API client. This response is the only one that contains its secret.
     */
    public function store(StoreApiClientRequest $request): ApiClientResource
    {
        $credentials = $this->machineClients->create($request->validated('name'), $request->validated('scopes'));

        $apiClient = ApiClient::query()->create([
            'name' => $request->validated('name'),
            'oauth_client_id' => $credentials->clientId,
        ]);

        $this->events->record(
            TenantEventType::ApiClientCreated,
            $apiClient->id,
            ['name' => $apiClient->name],
            Principal::fromRequest($request),
        );

        return (new ApiClientResource($apiClient))->additional(['meta' => ['client_secret' => $credentials->secret]]);
    }

    /**
     * Revoke an API client and all its tokens.
     */
    public function destroy(Request $request, string $tenant, ApiClient $apiClient): Response
    {
        Gate::authorize('delete', $apiClient);
        $apiClient = ApiClient::query()->whereNull('revoked_at')->lockForUpdate()->findOrFail($apiClient->id);

        $apiClient->update(['revoked_at' => now()]);
        $this->machineClients->revoke($apiClient->oauth_client_id);
        $this->events->record(
            TenantEventType::ApiClientRevoked,
            $apiClient->id,
            ['name' => $apiClient->name],
            Principal::fromRequest($request),
        );

        return response()->noContent();
    }
}

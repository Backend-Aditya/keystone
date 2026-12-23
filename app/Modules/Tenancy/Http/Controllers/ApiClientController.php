<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Tenancy\Http\Requests\StoreApiClientRequest;
use App\Modules\Tenancy\Http\Resources\ApiClientResource;
use App\Modules\Tenancy\Models\ApiClient;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ApiClientController extends Controller
{
    public function __construct(private readonly MachineClients $machineClients) {}

    /**
     * List the tenant's active API clients.
     */
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ApiClient::class);

        return ApiClientResource::collection(
            ApiClient::query()->whereNull('revoked_at')->oldest()->orderBy('id')->get(),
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

        return (new ApiClientResource($apiClient))->additional(['meta' => ['client_secret' => $credentials->secret]]);
    }

    /**
     * Revoke an API client and all its tokens.
     */
    public function destroy(string $tenant, ApiClient $apiClient): Response
    {
        Gate::authorize('delete', $apiClient);
        abort_if($apiClient->revoked_at !== null, 404);

        $apiClient->update(['revoked_at' => now()]);
        $this->machineClients->revoke($apiClient->oauth_client_id);

        return response()->noContent();
    }
}

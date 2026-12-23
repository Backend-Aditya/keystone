<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Http\Requests\StoreTenantRequest;
use App\Modules\Tenancy\Http\Resources\TenantResource;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TenantController extends Controller
{
    public function __construct(private readonly TenantEvents $events) {}

    /**
     * List the principal's tenants.
     */
    public function index(Request $request, TenantContext $context): AnonymousResourceCollection
    {
        $tenants = $context->asPrincipal(
            Principal::fromRequest($request),
            fn () => Tenant::query()->orderBy('name')->orderBy('id')->get(),
        );

        return TenantResource::collection($tenants);
    }

    /**
     * Create a tenant owned by the current user.
     */
    public function store(StoreTenantRequest $request, TenantContext $context): TenantResource
    {
        $tenant = new Tenant($request->safe()->only('name'));
        $tenant->id = $tenant->newUniqueId();
        $creator = Principal::fromRequest($request);

        // The policies also check inserted rows, so the new tenant must be active before it exists.
        $context->run($tenant->id, function () use ($tenant, $creator): void {
            $tenant->save();

            $membership = Membership::query()->create(['user_id' => $creator->id, 'role' => TenantRole::Owner]);

            $this->events->record(TenantEventType::TenantCreated, $tenant->id, ['name' => $tenant->name], $creator);
            $this->events->record(TenantEventType::MemberAdded, $membership->id, [
                'user_id' => $membership->user_id,
                'role' => $membership->role,
            ], $creator);
        });

        return new TenantResource($tenant);
    }

    /**
     * Show the tenant.
     */
    public function show(Tenant $tenant): TenantResource
    {
        return new TenantResource($tenant);
    }

    /**
     * Delete the tenant with everything in it, and disable its API clients.
     */
    public function destroy(Request $request, Tenant $tenant, MachineClients $machineClients): Response
    {
        Gate::authorize('delete', $tenant);
        $tenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->id);

        ApiClient::query()->whereNull('revoked_at')->pluck('oauth_client_id')
            ->each(fn (string $clientId) => $machineClients->revoke($clientId));

        $tenant->delete();
        $this->events->record(
            TenantEventType::TenantDeleted,
            $tenant->id,
            ['name' => $tenant->name],
            Principal::fromRequest($request),
        );

        return response()->noContent();
    }
}

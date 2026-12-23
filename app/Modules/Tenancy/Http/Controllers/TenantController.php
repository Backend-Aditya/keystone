<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Http\Requests\StoreTenantRequest;
use App\Modules\Tenancy\Http\Resources\TenantResource;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TenantController extends Controller
{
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

        // The policies also check inserted rows, so the new tenant must be active before it exists.
        $context->run($tenant->id, function () use ($tenant, $request): void {
            $tenant->save();

            Membership::query()->create([
                'user_id' => Principal::fromRequest($request)->id,
                'role' => TenantRole::Owner,
            ]);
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
}

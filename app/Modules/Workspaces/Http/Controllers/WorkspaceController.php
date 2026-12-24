<?php

namespace App\Modules\Workspaces\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Tenancy\Contracts\PageFromRequest;
use App\Modules\Tenancy\Contracts\TenantCache;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Workspaces\Http\Requests\StoreWorkspaceRequest;
use App\Modules\Workspaces\Http\Requests\UpdateWorkspaceRequest;
use App\Modules\Workspaces\Http\Resources\WorkspaceResource;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class WorkspaceController extends Controller
{
    public function __construct(private readonly TenantEvents $events) {}

    /**
     * List the tenant's workspaces.
     */
    public function index(Request $request, TenantCache $cache): JsonResponse
    {
        $read = fn (): string => (string) WorkspaceResource::collection(PageFromRequest::paginate($request, Workspace::query()))
            ->toResponse($request)
            ->getContent();

        // Every member may see every workspace. The links in the page depend on the whole URL.
        $json = $cache->remember('workspaces:'.hash('sha256', $request->fullUrl()), $read);

        return JsonResponse::fromJsonString($json, headers: ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Create a workspace.
     */
    public function store(StoreWorkspaceRequest $request): WorkspaceResource
    {
        $workspace = Workspace::query()->create($request->validated());

        $this->events->record(TenantEventType::WorkspaceCreated, $workspace->id, [
            'name' => $workspace->name,
            'slug' => $workspace->slug,
        ], Principal::fromRequest($request));

        return new WorkspaceResource($workspace);
    }

    /**
     * Show a workspace.
     */
    public function show(string $tenant, Workspace $workspace): WorkspaceResource
    {
        return new WorkspaceResource($workspace);
    }

    /**
     * Rename a workspace.
     */
    public function update(UpdateWorkspaceRequest $request, string $tenant, Workspace $workspace): WorkspaceResource
    {
        $workspace = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
        $previousName = $workspace->name;
        $workspace->update($request->validated());

        if ($workspace->wasChanged('name')) {
            $this->events->record(TenantEventType::WorkspaceRenamed, $workspace->id, [
                'name' => $workspace->name,
                'previous_name' => $previousName,
            ], Principal::fromRequest($request));
        }

        return new WorkspaceResource($workspace);
    }

    /**
     * Delete a workspace.
     */
    public function destroy(Request $request, string $tenant, Workspace $workspace): Response
    {
        Gate::authorize('delete', $workspace);

        // A simultaneous request may have deleted the workspace already.
        $workspace = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
        $workspace->delete();
        $this->events->record(TenantEventType::WorkspaceDeleted, $workspace->id, [
            'name' => $workspace->name,
            'slug' => $workspace->slug,
        ], Principal::fromRequest($request));

        return response()->noContent();
    }
}

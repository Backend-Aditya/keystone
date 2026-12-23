<?php

namespace App\Modules\Workspaces\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Workspaces\Http\Requests\StoreWorkspaceRequest;
use App\Modules\Workspaces\Http\Requests\UpdateWorkspaceRequest;
use App\Modules\Workspaces\Http\Resources\WorkspaceResource;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class WorkspaceController extends Controller
{
    /**
     * List the tenant's workspaces.
     */
    public function index(): AnonymousResourceCollection
    {
        return WorkspaceResource::collection(Workspace::query()->orderBy('name')->orderBy('id')->get());
    }

    /**
     * Create a workspace.
     */
    public function store(StoreWorkspaceRequest $request): WorkspaceResource
    {
        return new WorkspaceResource(Workspace::query()->create($request->validated()));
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
        $workspace->update($request->validated());

        return new WorkspaceResource($workspace);
    }

    /**
     * Delete a workspace.
     */
    public function destroy(string $tenant, Workspace $workspace): Response
    {
        Gate::authorize('delete', $workspace);

        $workspace->delete();

        return response()->noContent();
    }
}

<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Http\Requests\StoreMemberRequest;
use App\Modules\Tenancy\Http\Requests\UpdateMemberRequest;
use App\Modules\Tenancy\Http\Resources\MemberResource;
use App\Modules\Tenancy\Models\Membership;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MemberController extends Controller
{
    /**
     * List the tenant's members.
     */
    public function index(): AnonymousResourceCollection
    {
        return MemberResource::collection(Membership::query()->with('user')->oldest()->orderBy('id')->get());
    }

    /**
     * Add an existing user to the tenant.
     */
    public function store(StoreMemberRequest $request): MemberResource
    {
        $membership = Membership::query()->create([
            'user_id' => $request->member()->id,
            'role' => $request->validated('role'),
        ]);

        return new MemberResource($membership);
    }

    /**
     * Change a member's role.
     */
    public function update(UpdateMemberRequest $request, string $tenant, Membership $member): MemberResource
    {
        if ($request->requestedRole() !== TenantRole::Owner) {
            $this->ensureAnotherOwnerRemains($member, 'role');
        }

        $member->update($request->validated());

        return new MemberResource($member);
    }

    /**
     * Remove a member from the tenant.
     */
    public function destroy(string $tenant, Membership $member): Response
    {
        Gate::authorize('delete', $member);

        $this->ensureAnotherOwnerRemains($member, 'member');
        $member->delete();

        return response()->noContent();
    }

    /**
     * Lock the owners first, so that two owners cannot remove each other at the same moment.
     *
     * @throws ValidationException
     */
    private function ensureAnotherOwnerRemains(Membership $member, string $errorKey): void
    {
        $ownerIds = Membership::query()
            ->where('role', TenantRole::Owner)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($ownerIds->all() === [$member->id]) {
            throw ValidationException::withMessages([$errorKey => 'A tenant must keep at least one owner.']);
        }
    }
}

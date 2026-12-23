<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Tenancy\Contracts\PageFromRequest;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Http\Requests\StoreMemberRequest;
use App\Modules\Tenancy\Http\Requests\UpdateMemberRequest;
use App\Modules\Tenancy\Http\Resources\MemberResource;
use App\Modules\Tenancy\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MemberController extends Controller
{
    public function __construct(private readonly TenantEvents $events) {}

    /**
     * List the tenant's members.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return MemberResource::collection(PageFromRequest::paginate($request, Membership::query()->with('user')));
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

        $this->events->record(TenantEventType::MemberAdded, $membership->id, [
            'user_id' => $membership->user_id,
            'role' => $membership->role,
        ], Principal::fromRequest($request));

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

        $member = Membership::query()->lockForUpdate()->findOrFail($member->id);
        $previousRole = $member->role;
        $member->update($request->validated());

        if ($member->wasChanged('role')) {
            $this->events->record(TenantEventType::MemberRoleChanged, $member->id, [
                'user_id' => $member->user_id,
                'role' => $member->role,
                'previous_role' => $previousRole,
            ], Principal::fromRequest($request));
        }

        return new MemberResource($member);
    }

    /**
     * Remove a member from the tenant.
     */
    public function destroy(Request $request, string $tenant, Membership $member): Response
    {
        Gate::authorize('delete', $member);

        $this->ensureAnotherOwnerRemains($member, 'member');

        // A simultaneous request may have removed the member already.
        $member = Membership::query()->lockForUpdate()->findOrFail($member->id);
        $member->delete();
        $this->events->record(
            TenantEventType::MemberRemoved,
            $member->id,
            ['user_id' => $member->user_id],
            Principal::fromRequest($request),
        );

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

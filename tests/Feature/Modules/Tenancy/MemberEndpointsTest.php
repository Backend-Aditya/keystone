<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;

const MEMBER_SCOPES = ['members:read', 'members:write'];

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}/members";
});

/**
 * Get the role stored for the user in the test's tenant, or null when the user is not a member.
 */
function storedRole(User $user): ?TenantRole
{
    return inTenant(test()->tenant, fn () => Membership::query()->firstWhere('user_id', $user->id)?->role);
}

it('lists members of the current tenant only', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    addMember(createTenant($this->owner), User::factory()->create());

    $response = api('GET', $this->url, userToken($this->owner, MEMBER_SCOPES))
        ->assertOk()
        ->assertJsonPath('data.0.type', 'members');

    expect($response->json('data.*.attributes.email'))->toEqualCanonicalizing([$this->owner->email, $member->email]);
});

it('adds an existing user by email, whatever its case', function () {
    $user = User::factory()->create(['email' => 'new@example.com']);

    api('POST', $this->url, userToken($this->owner, MEMBER_SCOPES), ['email' => 'New@Example.com', 'role' => 'admin'])
        ->assertCreated()
        ->assertJsonPath('data.attributes.email', 'new@example.com')
        ->assertJsonPath('data.attributes.role', 'admin');

    expect(storedRole($user))->toBe(TenantRole::Admin);
});

it('rejects an unknown email', function () {
    api('POST', $this->url, userToken($this->owner, MEMBER_SCOPES), ['email' => 'nobody@example.com', 'role' => 'member'])
        ->assertJsonValidationErrors(['email' => 'No user has this email address.']);
});

it('rejects an unverified user, who may not own the email address', function () {
    $user = User::factory()->unverified()->create();

    api('POST', $this->url, userToken($this->owner, MEMBER_SCOPES), ['email' => $user->email, 'role' => 'admin'])
        ->assertJsonValidationErrors(['email' => 'No user has this email address.']);

    expect(storedRole($user))->toBeNull();
});

it('rejects a user who is already a member', function () {
    api('POST', $this->url, userToken($this->owner, MEMBER_SCOPES), ['email' => $this->owner->email, 'role' => 'member'])
        ->assertJsonValidationErrors(['email' => 'This user is already a member.']);
});

it('rejects an invalid role', function (mixed $role) {
    api('POST', $this->url, userToken($this->owner, MEMBER_SCOPES), ['email' => User::factory()->create()->email, 'role' => $role])
        ->assertJsonValidationErrors('role');
})->with(['unknown' => 'superuser', 'missing' => null, 'array' => [['owner']]]);

it('returns 403 when a member adds someone', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    $new = User::factory()->create();

    api('POST', $this->url, userToken($member, MEMBER_SCOPES), ['email' => $new->email, 'role' => 'member'])->assertForbidden();

    expect(storedRole($new))->toBeNull();
});

it('returns 403 when an admin grants the owner role', function () {
    $admin = User::factory()->create();
    $membership = addMember($this->tenant, $admin, TenantRole::Admin);
    $token = userToken($admin, MEMBER_SCOPES);

    api('POST', $this->url, $token, ['email' => User::factory()->create()->email, 'role' => 'owner'])->assertForbidden();
    api('PATCH', "{$this->url}/{$membership->id}", $token, ['role' => 'owner'])->assertForbidden();

    expect(storedRole($admin))->toBe(TenantRole::Admin);
});

it('changes a member\'s role', function () {
    $member = User::factory()->create();
    $membership = addMember($this->tenant, $member);

    api('PATCH', "{$this->url}/{$membership->id}", userToken($this->owner, MEMBER_SCOPES), ['role' => 'admin'])
        ->assertOk()
        ->assertJsonPath('data.attributes.role', 'admin');

    expect(storedRole($member))->toBe(TenantRole::Admin);
});

it('lets a member leave', function () {
    $member = User::factory()->create();
    $membership = addMember($this->tenant, $member);

    api('DELETE', "{$this->url}/{$membership->id}", userToken($member, MEMBER_SCOPES))->assertNoContent();

    expect(storedRole($member))->toBeNull();
});

it('returns 404 for a membership in another tenant', function () {
    $foreign = addMember(createTenant($this->owner), User::factory()->create());
    $token = userToken($this->owner, MEMBER_SCOPES);

    api('PATCH', "{$this->url}/{$foreign->id}", $token, ['role' => 'admin'])->assertNotFound();
    api('DELETE', "{$this->url}/{$foreign->id}", $token)->assertNotFound();
});

it('refuses to remove or demote the last owner', function () {
    $membership = inTenant($this->tenant, fn () => Membership::sole());
    $token = userToken($this->owner, MEMBER_SCOPES);
    $message = 'A tenant must keep at least one owner.';

    api('PATCH', "{$this->url}/{$membership->id}", $token, ['role' => 'member'])->assertJsonValidationErrors(['role' => $message]);
    api('DELETE', "{$this->url}/{$membership->id}", $token)->assertJsonValidationErrors(['member' => $message]);

    expect(storedRole($this->owner))->toBe(TenantRole::Owner);
});

it('lets an owner step down when another owner remains', function () {
    $membership = inTenant($this->tenant, fn () => Membership::sole());
    addMember($this->tenant, User::factory()->create(), TenantRole::Owner);

    api('PATCH', "{$this->url}/{$membership->id}", userToken($this->owner, MEMBER_SCOPES), ['role' => 'member'])->assertOk();

    expect(storedRole($this->owner))->toBe(TenantRole::Member);
});

<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Policies\MembershipPolicy;
use App\Modules\Tenancy\Services\CurrentTenantAccess;

function policyFor(TenantRole $role): MembershipPolicy
{
    $access = new CurrentTenantAccess;
    $access->grantToUser($role);

    return new MembershipPolicy($access);
}

function user(int $id): User
{
    return (new User)->forceFill(['id' => $id]);
}

function membership(int $userId, TenantRole $role): Membership
{
    return (new Membership)->forceFill(['user_id' => $userId, 'role' => $role]);
}

test('who can add a member with a role', function (string $actor, string $newRole, bool $allowed) {
    expect(policyFor(TenantRole::from($actor))->create(user(1), TenantRole::from($newRole)))->toBe($allowed);
})->with([
    ['owner', 'owner', true], ['owner', 'admin', true], ['owner', 'member', true],
    ['admin', 'owner', false], ['admin', 'admin', true], ['admin', 'member', true],
    ['member', 'owner', false], ['member', 'admin', false], ['member', 'member', false],
]);

test('who can change a member\'s role', function (string $actor, string $current, string $newRole, bool $allowed) {
    $target = membership(2, TenantRole::from($current));

    expect(policyFor(TenantRole::from($actor))->update(user(1), $target, TenantRole::from($newRole)))->toBe($allowed);
})->with([
    ['owner', 'owner', 'member', true], ['owner', 'member', 'owner', true],
    ['admin', 'owner', 'member', false], ['admin', 'member', 'owner', false], ['admin', 'member', 'admin', true],
    ['member', 'member', 'admin', false],
]);

test('who can remove a member', function (string $actor, string $target, bool $isSelf, bool $allowed) {
    $membership = membership($isSelf ? 1 : 2, TenantRole::from($target));

    expect(policyFor(TenantRole::from($actor))->delete(user(1), $membership))->toBe($allowed);
})->with([
    ['owner', 'owner', false, true], ['owner', 'member', false, true],
    ['admin', 'owner', false, false], ['admin', 'admin', false, true], ['admin', 'member', false, true],
    ['member', 'member', false, false],
    ['member', 'member', true, true], ['admin', 'admin', true, true], ['owner', 'owner', true, true],
]);

<?php

use App\Models\User;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Notifications\Models\MemberNotification;
use App\Modules\Tenancy\Contracts\TenantEvent;
use App\Modules\Tenancy\Contracts\TenantEventType;

const NOTIFICATION_SCOPES = ['notifications:read', 'notifications:write'];

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->user = User::factory()->create();
    addMember($this->tenant, $this->user);
    $this->url = "/tenants/{$this->tenant->id}/notifications";
    $this->token = userToken($this->user, NOTIFICATION_SCOPES);
});

/**
 * @param  array<string, mixed>  $data
 */
function memberEvent(TenantEventType $type, array $data = [], ?Principal $actor = null): TenantEvent
{
    return tenantEvent(test()->tenant, $type, ['user_id' => test()->user->id, ...$data], $actor ?? userPrincipal(test()->owner));
}

function notificationFor(User $user): MemberNotification
{
    return inTenant(test()->tenant, fn () => MemberNotification::factory()->for($user)->create());
}

it('notifies a user who was added, and whose role changed', function () {
    $added = memberEvent(TenantEventType::MemberAdded, ['role' => 'member']);
    deliver('notifications', $added, $added);
    deliver('notifications', memberEvent(TenantEventType::MemberRoleChanged, ['role' => 'admin', 'previous_role' => 'member']));

    $response = api('GET', $this->url, $this->token)->assertOk()->assertJsonCount(2, 'data');

    expect($response->json('data.0.type'))->toBe('member_notifications')
        ->and($response->json('data.*.attributes.event'))->toBe(['member.role_changed', 'member.added'])
        ->and($response->json('data.0.attributes.data'))->toEqual(['role' => 'admin', 'previous_role' => 'member'])
        ->and($response->json('data.0.attributes.read_at'))->toBeNull();
    api('GET', $this->url, userToken($this->owner, NOTIFICATION_SCOPES))->assertJsonCount(0, 'data');
});

it('does not notify users about what they did themselves', function () {
    deliver('notifications', memberEvent(TenantEventType::MemberAdded, ['role' => 'owner'], userPrincipal($this->user)));

    api('GET', $this->url, $this->token)->assertJsonCount(0, 'data');
});

it('ignores events that are not about a member', function () {
    deliver('notifications', tenantEvent($this->tenant, TenantEventType::WorkspaceCreated, ['name' => 'Design']));

    expect(inTenant($this->tenant, fn () => MemberNotification::count()))->toBe(0);
});

it('removes a user\'s notifications when they leave the tenant', function () {
    notificationFor($this->user);
    $kept = notificationFor($this->owner);

    deliver('notifications', memberEvent(TenantEventType::MemberRemoved));

    expect(inTenant($this->tenant, fn () => MemberNotification::pluck('id')->all()))->toBe([$kept->id]);
});

it('skips a user whose account no longer exists', function () {
    $event = memberEvent(TenantEventType::MemberAdded, ['role' => 'member']);
    $this->user->delete();

    deliver('notifications', $event);

    expect(inTenant($this->tenant, fn () => MemberNotification::count()))->toBe(0);
});

it('marks a notification as read and unread', function () {
    $url = "{$this->url}/".notificationFor($this->user)->id;

    $readAt = api('PATCH', $url, $this->token, ['read' => true])->assertOk()->json('data.attributes.read_at');
    $this->travel(1)->hours();
    $readAgainAt = api('PATCH', $url, $this->token, ['read' => true])->json('data.attributes.read_at');

    expect($readAt)->not->toBeNull()
        ->and($readAgainAt)->toBe($readAt);
    api('PATCH', $url, $this->token, ['read' => false])->assertJsonPath('data.attributes.read_at', null);
});

it('rejects an invalid read value', function (array $input) {
    $url = "{$this->url}/".notificationFor($this->user)->id;

    api('PATCH', $url, $this->token, $input)->assertJsonValidationErrors('read');
})->with([[[]], [['read' => 'maybe']], [['read' => null]]]);

it('returns 404 for another member\'s notification in the same tenant', function () {
    $notification = notificationFor($this->owner);

    api('PATCH', "{$this->url}/{$notification->id}", $this->token, ['read' => true])->assertNotFound();

    expect(inTenant($this->tenant, fn () => $notification->fresh()->read_at))->toBeNull();
});

it('pages through notifications, 50 at a time', function () {
    inTenant($this->tenant, fn () => MemberNotification::factory()->for($this->user)->count(51)->create());

    $first = api('GET', $this->url, $this->token)->assertJsonCount(50, 'data');
    api('GET', $this->url.'?'.parse_url($first->json('links.next'), PHP_URL_QUERY), $this->token)->assertJsonCount(1, 'data');
    api('GET', "{$this->url}?cursor=x", $this->token)->assertBadRequest();
});

it('requires the matching scope', function () {
    $url = "{$this->url}/".notificationFor($this->user)->id;

    api('GET', $this->url, userToken($this->user, ['notifications:write']))->assertForbidden();
    api('PATCH', $url, userToken($this->user, ['notifications:read']), ['read' => true])->assertForbidden();
});

it('does not offer notification scopes to machine clients', function () {
    createMachineClient(['notifications:read']);
})->throws(InvalidArgumentException::class);

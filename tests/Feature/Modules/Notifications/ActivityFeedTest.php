<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\ApiClient;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}/activity";
    $this->token = userToken($this->owner, ['activity:read']);
});

it('shows every type of event with its actor and data', function (TenantEventType $type) {
    $event = tenantEvent($this->tenant, $type, ['name' => 'Design'], userPrincipal($this->owner));
    deliver('activity', $event, $event);

    $response = api('GET', $this->url, $this->token)->assertOk()->assertJsonCount(1, 'data');

    expect($response->json('data.0.type'))->toBe('activity_entries')
        ->and($response->json('data.0.attributes'))->toEqual([
            'event' => $type->value,
            'actor' => ['type' => 'user', 'id' => (string) $this->owner->id],
            'subject_id' => $event->subjectId,
            'data' => ['name' => 'Design'],
            'occurred_at' => $event->occurredAt->startOfSecond()->toJSON(),
        ]);
})->with(TenantEventType::cases());

it('lists the newest entries first, 50 per page', function () {
    $names = array_map(fn (int $number) => "Workspace {$number}", range(1, 51));
    deliver('activity', ...array_map(
        fn (string $name) => tenantEvent($this->tenant, TenantEventType::WorkspaceCreated, ['name' => $name], userPrincipal($this->owner)),
        $names,
    ));

    $first = api('GET', $this->url, $this->token)->assertOk();
    $second = api('GET', $this->url.'?'.parse_url($first->json('links.next'), PHP_URL_QUERY), $this->token)->assertOk();

    expect($first->json('data.*.attributes.data.name'))->toBe(array_slice(array_reverse($names), 0, 50))
        ->and($second->json('data.*.attributes.data.name'))->toBe(['Workspace 1'])
        ->and($second->json('links.next'))->toBeNull();
});

it('returns 400 for a forged cursor', function (string $cursor) {
    api('GET', $this->url.'?cursor='.urlencode($cursor), $this->token)->assertBadRequest();
})->with([
    'not a cursor' => ['x'],
    'wrong column' => [base64_encode('{"name":"x","_pointsToNextItems":true}')],
    'malformed id' => [base64_encode('{"id":"x","_pointsToNextItems":true}')],
]);

it('returns 403 to a plain member, since the feed reveals API clients', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);

    api('GET', $this->url, userToken($member, ['activity:read']))->assertForbidden();
});

it('lets admins and machine clients read the feed', function () {
    $admin = User::factory()->create();
    addMember($this->tenant, $admin, TenantRole::Admin);
    $credentials = createMachineClient(['activity:read']);
    inTenant($this->tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));

    api('GET', $this->url, userToken($admin, ['activity:read']))->assertOk();
    api('GET', $this->url, machineToken($credentials, ['activity:read']))->assertOk();
});

it('returns 403 without the scope', function () {
    api('GET', $this->url, userToken($this->owner, ['tenants:read']))->assertForbidden();
});

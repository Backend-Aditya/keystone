<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Models\ApiClient;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}/usage";
    $this->token = userToken($this->owner, ['usage:read']);
});

/**
 * Deliver one event of each type, each of them twice.
 */
function deliverTwice(TenantEventType ...$types): void
{
    foreach ($types as $type) {
        $event = tenantEvent(test()->tenant, $type);
        deliver('usage', $event, $event);
    }
}

it('counts members, workspaces and API clients, although events repeat', function () {
    deliverTwice(
        TenantEventType::TenantCreated,
        TenantEventType::MemberAdded,
        TenantEventType::MemberAdded,
        TenantEventType::MemberAdded,
        TenantEventType::MemberRoleChanged,
        TenantEventType::MemberRemoved,
        TenantEventType::WorkspaceCreated,
        TenantEventType::WorkspaceRenamed,
        TenantEventType::WorkspaceCreated,
        TenantEventType::WorkspaceDeleted,
        TenantEventType::ApiClientCreated,
        TenantEventType::ApiClientCreated,
        TenantEventType::ApiClientRevoked,
        TenantEventType::ApiClientCreated,
        TenantEventType::ApiClientCreated,
    );
    deliver('usage', tenantEvent(createTenant(), TenantEventType::WorkspaceCreated));

    api('GET', $this->url, $this->token)
        ->assertOk()
        ->assertJsonPath('data.id', $this->tenant->id)
        ->assertJsonPath('data.attributes', ['members' => 2, 'workspaces' => 1, 'api_clients' => 3, 'api_requests' => ['today' => 0, 'this_month' => 0]]);
});

it('shows zero for a tenant without events', function () {
    api('GET', $this->url, $this->token)
        ->assertOk()
        ->assertJsonPath('data.id', $this->tenant->id)
        ->assertJsonPath('data.attributes', ['members' => 0, 'workspaces' => 0, 'api_clients' => 0, 'api_requests' => ['today' => 0, 'this_month' => 0]]);
});

it('never shows a negative count for records older than the event log', function () {
    deliverTwice(TenantEventType::WorkspaceDeleted);

    api('GET', $this->url, $this->token)->assertJsonPath('data.attributes.workspaces', 0);
});

it('returns 403 to a plain member and lets a machine client read', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    $credentials = createMachineClient(['usage:read']);
    inTenant($this->tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));

    api('GET', $this->url, userToken($member, ['usage:read']))->assertForbidden();
    api('GET', $this->url, machineToken($credentials, ['usage:read']))->assertOk();
});

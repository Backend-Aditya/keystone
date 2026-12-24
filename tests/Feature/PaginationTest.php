<?php

use App\Models\User;
use App\Modules\Notifications\Models\MemberNotification;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Workspaces\Models\Workspace;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->token = userToken($this->owner, ['members:read', 'clients:read', 'workspaces:read', 'activity:read', 'audit:read', 'notifications:read']);
});

/**
 * Give the tenant three records of the list. The owner is already its first member.
 */
function fillList(string $list): void
{
    $test = test();

    match ($list) {
        'members' => array_map(fn () => addMember($test->tenant, User::factory()->create()), range(1, 2)),
        'api-clients' => inTenant($test->tenant, fn () => ApiClient::factory()->count(3)->create()),
        'workspaces' => inTenant($test->tenant, fn () => Workspace::factory()->count(3)->create()),
        'activity', 'audit-log' => deliver($list === 'activity' ? 'activity' : 'audit', ...array_map(
            fn () => tenantEvent($test->tenant, TenantEventType::WorkspaceCreated, ['name' => 'Design']),
            range(1, 3),
        )),
        'notifications' => inTenant($test->tenant, fn () => MemberNotification::factory()->for($test->owner)->count(3)->create()),
    };
}

/** Whether a list shows its newest records first. */
$lists = [
    'members' => ['members', false],
    'api-clients' => ['api-clients', false],
    'workspaces' => ['workspaces', false],
    'activity' => ['activity', true],
    'audit-log' => ['audit-log', true],
    'notifications' => ['notifications', true],
];

it('pages through every record once, in order of creation', function (string $list, bool $newestFirst) {
    fillList($list);
    $url = "/tenants/{$this->tenant->id}/{$list}";

    $first = api('GET', "{$url}?page[size]=2", $this->token)->assertOk()->assertJsonCount(2, 'data');
    $second = api('GET', $url.'?'.parse_url($first->json('links.next'), PHP_URL_QUERY), $this->token)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('links.next', null);
    $back = api('GET', $url.'?'.parse_url($second->json('links.prev'), PHP_URL_QUERY), $this->token)->assertOk();

    $ids = collect([...$first->json('data.*.id'), ...$second->json('data.*.id')]);

    expect($ids->unique())->toHaveCount(3)
        ->and($ids->all())->toBe(($newestFirst ? $ids->sortDesc() : $ids->sort())->values()->all())
        ->and($back->json('data.*.id'))->toBe($first->json('data.*.id'));
})->with($lists);

it('returns 50 records when no size is given', function () {
    inTenant($this->tenant, fn () => Workspace::factory()->count(51)->create());

    api('GET', "/tenants/{$this->tenant->id}/workspaces", $this->token)->assertOk()->assertJsonCount(50, 'data');
});

it('rejects an invalid page', function (string $query, string $parameter) {
    foreach (['members', 'api-clients', 'workspaces', 'activity', 'audit-log', 'notifications'] as $list) {
        api('GET', "/tenants/{$this->tenant->id}/{$list}?{$query}", $this->token)
            ->assertBadRequest()
            ->assertJsonPath('errors.0.source.parameter', $parameter);
    }
})->with([
    'size zero' => ['page[size]=0', 'page[size]'],
    'size too large' => ['page[size]=101', 'page[size]'],
    'size not a number' => ['page[size]=x', 'page[size]'],
    'size a list' => ['page[size][]=2', 'page[size]'],
    'not a cursor' => ['page[cursor]=x', 'page[cursor]'],
    'cursor a list' => ['page[cursor][]=x', 'page[cursor]'],
    'cursor of another column' => ['page[cursor]='.base64_encode('{"name":"x","_pointsToNextItems":true}'), 'page[cursor]'],
    'cursor with a malformed id' => ['page[cursor]='.base64_encode('{"id":"x","_pointsToNextItems":true}'), 'page[cursor]'],
    'cursor without a direction' => ['page[cursor]='.base64_encode('{"id":"01970000-0000-7000-8000-000000000000"}'), 'page[cursor]'],
    'unsupported page number' => ['page[number]=2', 'page[number]'],
    'page not an object' => ['page=2', 'page'],
]);

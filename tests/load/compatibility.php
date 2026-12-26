<?php

/*
 * Reads, creates, changes and deletes through the API, then waits until every consumer has applied the events.
 */

$baseUrl = $argv[1] ?? exit("Usage: php compatibility.php BASE_URL\n");
$tenant = json_decode(file_get_contents(__DIR__.'/tenants.json'), true, flags: JSON_THROW_ON_ERROR)[0];

/**
 * @param  array<string, mixed>|null  $body
 */
function call(string $method, string $path, int $expectedStatus, ?array $body = null): mixed
{
    global $baseUrl, $tenant;

    $curl = curl_init("{$baseUrl}/api/v1/tenants/{$tenant['id']}{$path}");
    curl_setopt_array($curl, ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR)]) + [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$tenant['token']}", 'Accept: application/vnd.api+json', 'Content-Type: application/json'],
    ]);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    if ($status !== $expectedStatus) {
        fwrite(STDERR, "FAILED: {$method} {$path} answered {$status} instead of {$expectedStatus}: ".substr((string) $response, 0, 500)."\n");
        exit(1);
    }

    return $response === '' ? null : json_decode((string) $response, true, flags: JSON_THROW_ON_ERROR);
}

foreach (['', '/members', '/workspaces', '/activity', '/usage', '/notifications', '/api-clients', '/audit-log'] as $path) {
    call('GET', $path, 200);
}

$usage = call('GET', '/usage', 200)['data']['attributes'];
$slug = 'compatibility-'.bin2hex(random_bytes(4));
$kept = call('POST', '/workspaces', 201, ['name' => 'Kept', 'slug' => $slug])['data']['id'];
$deleted = call('POST', '/workspaces', 201, ['name' => 'Deleted', 'slug' => "{$slug}-2"])['data']['id'];
call('PATCH', "/workspaces/{$kept}", 200, ['name' => 'Renamed']);
call('DELETE', "/workspaces/{$deleted}", 204);
call('GET', "/workspaces/{$deleted}", 404);
$expected = ['workspace.created', 'workspace.created', 'workspace.deleted', 'workspace.renamed'];

/**
 * @return list<string> the events of this run in a list of entries
 */
$events = function (string $path) use ($kept, $deleted): array {
    $entries = array_filter(
        call('GET', "{$path}?page[size]=20", 200)['data'],
        fn (array $entry): bool => array_intersect([$kept, $deleted], array_map(strval(...), array_filter($entry['attributes'], is_scalar(...)))) !== [],
    );
    $names = array_values(array_map(fn (array $entry): string => $entry['attributes']['event'], $entries));
    sort($names);

    return $names;
};

for ($second = 0; $second < 60; $second++) {
    $state = [
        'activity' => $events('/activity'),
        'audit log' => $events('/audit-log'),
        'workspaces counted' => call('GET', '/usage', 200)['data']['attributes']['workspaces'] - $usage['workspaces'],
    ];

    if ($state === ['activity' => $expected, 'audit log' => $expected, 'workspaces counted' => 1]) {
        call('DELETE', "/workspaces/{$kept}", 204);
        echo "OK: the older version works on this schema.\n";
        exit(0);
    }

    sleep(1);
}

fwrite(STDERR, 'FAILED: events are missing. '.json_encode($state)."\n");
exit(1);

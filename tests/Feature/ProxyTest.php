<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Route::get('/_test/caller', fn (Request $request) => [
        'ip' => $request->ip(),
        'url' => $request->url(),
        'signed' => $request->hasValidSignature(),
    ])->name('test.caller');
    Route::getRoutes()->refreshNameLookups();
});

/**
 * Call the app the way the load balancer does: over HTTP, from a private address.
 */
function callBehindProxies(array $headers, string $uri = '/_test/caller'): array
{
    return test()->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
        ->get('http://keystone.example'.$uri, $headers)->assertOk()->json();
}

it('finds the caller behind two proxies, whatever the caller claims', function (string $forwardedFor) {
    config(['trustedproxy.proxies' => '10.0.0.0/16']);

    expect(callBehindProxies(['X-Forwarded-For' => $forwardedFor])['ip'])->toBe('203.0.113.9');
})->with([
    // On AWS, CloudFront writes the last address, and the load balancer adds nothing.
    'one address' => '203.0.113.9',
    'forged addresses, on AWS' => '10.0.9.9, 198.51.100.1, 203.0.113.9',
    'honest caller' => '203.0.113.9, 10.0.2.8',
    'forged address in front' => '198.51.100.1, 203.0.113.9, 10.0.2.8',
    'forged address of a proxy' => '10.0.9.9, 203.0.113.9, 10.0.2.8',
]);

it('believes no header unless a proxy is trusted', function () {
    config(['trustedproxy.proxies' => null]);

    expect(callBehindProxies(['X-Forwarded-For' => '203.0.113.9'])['ip'])->toBe('10.0.1.7');
});

it('uses the scheme of its own URL, although the proxies call it over HTTP', function () {
    config(['trustedproxy.proxies' => '10.0.0.0/16', 'app.url' => 'https://keystone.example']);
    $headers = ['X-Forwarded-For' => '203.0.113.9, 10.0.2.8', 'X-Forwarded-Proto' => 'http', 'X-Forwarded-Port' => '80'];

    expect(callBehindProxies($headers)['url'])->toBe('https://keystone.example/_test/caller');

    // As in the links that verify an email address.
    URL::useOrigin('https://keystone.example');
    $link = URL::temporarySignedRoute('test.caller', now()->addMinute());

    expect(callBehindProxies($headers, substr($link, strlen('https://keystone.example')))['signed'])->toBeTrue();
});

it('ignores a host that the caller claims to be forwarded', function () {
    config(['trustedproxy.proxies' => '10.0.0.0/16']);

    expect(callBehindProxies(['X-Forwarded-Host' => 'evil.example'])['url'])->toContain('://keystone.example/');
});

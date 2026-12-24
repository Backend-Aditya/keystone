<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\OctaneWorker;

beforeEach(function () {
    // The worker sees only committed rows. Leave the test's transaction, and clean up by hand.
    DB::commit();
    $this->alice = User::factory()->create(['name' => 'Alice']);
    $this->bob = User::factory()->create(['name' => 'Bob']);
    $this->acme = createTenant($this->alice, 'Acme');
    $this->globex = createTenant($this->bob, 'Globex');
    $this->aliceToken = userToken($this->alice, Passport::scopeIds());
    $this->bobToken = userToken($this->bob, Passport::scopeIds());
    $this->worker = new OctaneWorker;
});

afterEach(function () {
    $this->worker->stop();

    foreach ([$this->acme, $this->globex] as $tenant) {
        inTenant($tenant, fn () => Tenant::query()->whereKey($tenant->id)->delete());
    }

    foreach (['sessions', 'oauth_access_tokens', 'oauth_clients', 'users'] as $table) {
        DB::table($table)->delete();
    }
});

it('gives each user their own tenant, workspaces and limit', function () {
    inTenant($this->acme, fn () => Workspace::factory()->create(['name' => 'Rockets']));
    inTenant($this->globex, fn () => Workspace::factory()->create(['name' => 'Lasers']));

    $visit = fn (Tenant $tenant, string $token) => [
        $this->worker->api('GET', "/tenants/{$tenant->id}", $token)->assertOk()->json('data.attributes.name'),
        $this->worker->api('GET', "/tenants/{$tenant->id}/workspaces", $token)->assertOk()->json('data.*.attributes.name'),
        rateLimit($this->worker->api('GET', '/tenants', $token)->assertOk())['available'],
        $this->worker->api('GET', '/tenants', $token)->json('data.*.id'),
    ];

    expect($visit($this->acme, $this->aliceToken))->toBe(['Acme', ['Rockets'], 59, [$this->acme->id]])
        ->and($visit($this->globex, $this->bobToken))->toBe(['Globex', ['Lasers'], 59, [$this->globex->id]])
        ->and($visit($this->acme, $this->aliceToken))->toBe(['Acme', ['Rockets'], 57, [$this->acme->id]]);
});

it('forgets who was signed in', function () {
    $this->worker->api('GET', "/tenants/{$this->acme->id}", $this->aliceToken)->assertOk();
    $this->worker->api('GET', "/tenants/{$this->acme->id}")->assertUnauthorized();
    $this->worker->api('GET', "/tenants/{$this->acme->id}", $this->bobToken)->assertNotFound();
});

it('forgets the access of the previous principal', function () {
    addMember($this->acme, $this->bob);
    $credentials = createMachineClient(['audit:read']);
    inTenant($this->acme, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));
    $url = "/tenants/{$this->acme->id}/audit-log";

    // Owners and machine clients may read the log. Members may not.
    $this->worker->api('GET', $url, machineToken($credentials, ['audit:read']))->assertOk();
    $this->worker->api('GET', $url, $this->bobToken)->assertForbidden();
    $this->worker->api('GET', $url, $this->aliceToken)->assertOk();
    $this->worker->api('GET', $url, $this->bobToken)->assertForbidden();
});

it('leaves nothing behind when a request fails inside the transaction of its tenant', function () {
    $this->worker->application()->make('router')
        ->middleware(['api', 'principal', 'tenant'])
        ->get('api/v1/tenants/{tenant}/failure', function () {
            DB::table('workspaces')->where('tenant_id', request()->route('tenant'))->update(['name' => 'Changed']);

            throw new RuntimeException('A bug.');
        });
    inTenant($this->acme, fn () => Workspace::factory()->create(['name' => 'Rockets']));

    $this->worker->api('GET', "/tenants/{$this->acme->id}/failure", $this->aliceToken)->assertInternalServerError();

    $connection = $this->worker->application()->make('db')->getConnections()['pgsql'];
    expect($connection->transactionLevel())->toBe(0)
        ->and($connection->scalar("select coalesce(current_setting('app.tenant_id', true), '')"))->toBe('')
        ->and($connection->table('workspaces')->count())->toBe(0);

    $this->worker->api('GET', "/tenants/{$this->globex->id}", $this->bobToken)->assertOk()->assertJsonPath('data.attributes.name', 'Globex');
    $this->worker->api('GET', "/tenants/{$this->acme->id}/workspaces", $this->aliceToken)->assertJsonPath('data.*.attributes.name', ['Rockets']);
});

it('shows each browser session its own user', function () {
    $visit = function (?User $user): ?string {
        $cookies = [];

        if ($user !== null) {
            $id = Str::random(40);
            $name = config()->string('session.cookie');
            DB::table('sessions')->insert([
                'id' => $id,
                'user_id' => $user->id,
                'payload' => base64_encode((string) json_encode([Auth::guard('web')->getName() => $user->id])),
                'last_activity' => time(),
            ]);
            $cookies[$name] = Crypt::encryptString(CookieValuePrefix::create($name, Crypt::getKey()).$id);
        }

        $response = $this->worker->send(Request::create('/settings/profile', cookies: $cookies, server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => (string) app(HandleInertiaRequests::class)->version(request())]));

        return $response->isRedirect() ? null : $response->assertOk()->json('props.auth.user.name');
    };

    expect($visit($this->alice))->toBe('Alice')
        ->and($visit($this->bob))->toBe('Bob')
        ->and($visit(null))->toBeNull()
        ->and($visit($this->alice))->toBe('Alice');
});

it('turns PHP warnings into errors, as outside a worker', function () {
    $this->worker->application()->make('router')->get('api/v1/warning', fn () => ['value' => [][request()->query('key', 'missing')]]);

    $this->worker->api('GET', '/warning')->assertInternalServerError();
});

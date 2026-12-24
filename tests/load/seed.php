<?php

/*
 * Fills the keystone_load database with tenants, and writes an access token for each to tests/load/tenants.json.
 */

use App\Models\User;
use App\Modules\Notifications\Models\ActivityEntry;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantPlan;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

require __DIR__.'/../../vendor/autoload.php';

// Set before Laravel reads .env, so that this can never fill another database.
$_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = 'keystone_load';
putenv('DB_DATABASE=keystone_load');

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::scalar('select current_database()') !== 'keystone_load') {
    exit("Not connected to keystone_load.\n");
}

app(ClientRepository::class)->createPersonalAccessGrantClient('Load test', 'users');
$tenants = [];

foreach (range(1, 50) as $number) {
    $owner = User::factory()->create();
    $tenant = new Tenant(['name' => "Tenant {$number}"]);
    $tenant->id = $tenant->newUniqueId();

    app(TenantContext::class)->run($tenant->id, function () use ($tenant, $owner): void {
        $tenant->forceFill(['plan' => TenantPlan::Enterprise])->save();
        Membership::factory()->for($owner)->create(['role' => TenantRole::Owner]);
        Workspace::factory()->count(50)->create();

        DB::table((new ActivityEntry)->getTable())->insert(array_map(fn () => [
            'id' => Str::uuid7(),
            'tenant_id' => $tenant->id,
            'event_id' => Str::uuid7(),
            'event' => 'workspace.created',
            'actor_type' => 'user',
            'actor_id' => (string) $owner->id,
            'subject_id' => Str::uuid7(),
            'data' => '{"name":"Design","slug":"design"}',
            'occurred_at' => now(),
        ], range(1, 200)));
    });

    $tenants[] = ['id' => $tenant->id, 'token' => $owner->createToken('Load test', Passport::scopeIds())->accessToken];
}

file_put_contents(__DIR__.'/tenants.json', json_encode($tenants, JSON_THROW_ON_ERROR));
echo count($tenants)." tenants are ready.\n";

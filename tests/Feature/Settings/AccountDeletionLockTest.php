<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('locks the remaining owners while an account is deleted, so two owners cannot leave at once', function () {
    config(['database.connections.pgsql_rival' => config('database.connections.pgsql')]);
    $user = User::factory()->create();
    $coOwner = User::factory()->create();
    $tenant = createTenant($user);
    addMember($tenant, $coOwner, TenantRole::Owner);
    $rivalError = null;

    User::deleting(function () use ($tenant, $coOwner, &$rivalError) {
        try {
            DB::connection('pgsql_rival')->transaction(function ($rival) use ($tenant, $coOwner) {
                $rival->select("select set_config('app.tenant_id', ?, true)", [$tenant->id]);

                return $rival->select('select id from memberships where user_id = ? for update nowait', [$coOwner->id]);
            });
        } catch (QueryException $e) {
            $rivalError = $e->getCode();
        }
    });

    // The rival connection can only see committed rows, so leave the test's transaction and clean up by hand.
    DB::commit();

    try {
        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('home'));

        expect($rivalError)->toBe('55P03')
            ->and(User::query()->whereKey($user->id)->exists())->toBeFalse();
    } finally {
        inTenant($tenant, fn () => $tenant->delete());
        DB::table('users')->whereIn('id', [$user->id, $coOwner->id])->delete();
        DB::purge('pgsql_rival');
    }
});

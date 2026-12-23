<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('connects as a role that cannot bypass row-level security', function () {
    $role = DB::selectOne('select rolname, rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolname)->toBe('keystone_app')
        ->and($role->rolsuper)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse();
});

it('does not own any table', function () {
    expect(DB::table('pg_tables')->where('tableowner', 'keystone_app')->count())->toBe(0);
});

it('gives the relay a role that cannot bypass row-level security or read tenant data', function () {
    $relay = DB::connection('pgsql_relay');
    $role = $relay->selectOne('select rolname, rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolname)->toBe('keystone_relay')
        ->and($role->rolsuper)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse()
        ->and(fn () => $relay->select('select * from memberships'))->toThrow(QueryException::class, 'permission denied');
});

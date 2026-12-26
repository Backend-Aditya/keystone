<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * Uses a new PostgreSQL server, because roles belong to a whole server. Its administrator is not a superuser, as on RDS.
 */

beforeEach(function () {
    $this->container = 'keystone-test-'.Str::lower(Str::random(8));
    Process::run(['docker', 'run', '-d', '--rm', '--name', $this->container, '-p', '127.0.0.1::5432', '-e', 'POSTGRES_PASSWORD=postgres', 'postgres:17-alpine'])->throw();
    $this->port = Str::afterLast(trim(Process::run(['docker', 'port', $this->container, '5432/tcp'])->throw()->output()), ':');
    retry(60, fn () => sql('postgres', 'postgres', 'select 1', 'postgres'), 500);
    sql('postgres', 'postgres', "create role administrator login createrole createdb password 'administrator'", 'postgres');
    sql('postgres', 'postgres', 'create database keystone owner administrator', 'postgres');
});

afterEach(fn () => Process::run(['docker', 'rm', '-f', $this->container]));

/**
 * @return list<array<string, mixed>>
 */
function sql(string $user, string $password, string $query, string $database = 'keystone'): array
{
    $pdo = new PDO('pgsql:host=127.0.0.1;port='.test()->port.";dbname={$database}", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    return $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
}

function artisanOnNewServer(array $command, string $appPassword = "app's password"): ProcessResult
{
    return Process::path(base_path())->env([
        'DB_DATABASE' => 'keystone',
        'DB_PASSWORD' => $appPassword,
        'DB_OWNER_PORT' => test()->port,
        'DB_OWNER_PASSWORD' => 'owner password',
        'DB_RELAY_PORT' => test()->port,
        'DB_RELAY_PASSWORD' => 'relay password',
        'DB_ADMIN_HOST' => '127.0.0.1',
        'DB_ADMIN_PORT' => test()->port,
        'DB_ADMIN_USERNAME' => 'administrator',
        'DB_ADMIN_PASSWORD' => 'administrator',
    ])->run([PHP_BINARY, 'artisan', ...$command]);
}

it('prepares a new server for the migrations and the restricted roles', function () {
    artisanOnNewServer(['db:prepare'])->throw();
    artisanOnNewServer(['migrate', '--database=pgsql_owner', '--force'])->throw();

    $roles = sql('administrator', 'administrator', "select rolname from pg_roles where rolname like 'keystone_%' and not (rolsuper or rolbypassrls or rolcreatedb or rolcreaterole or rolreplication) order by 1");

    expect(array_column($roles, 'rolname'))->toBe(['keystone_app', 'keystone_owner', 'keystone_relay'])
        ->and(sql('keystone_app', "app's password", 'select count(*) as n from tenants'))->toBe([['n' => 0]])
        ->and(sql('keystone_app', "app's password", "select count(*) as n from pg_tables where tableowner <> 'keystone_owner' and schemaname = 'public'"))->toBe([['n' => 0]])
        ->and(sql('keystone_relay', 'relay password', 'select count(*) as n from outbox'))->toBe([['n' => 0]])
        ->and(fn () => sql('keystone_relay', 'relay password', 'select * from memberships'))->toThrow(PDOException::class, 'permission denied')
        ->and(fn () => sql('keystone_app', "app's password", 'create table x (id int)'))->toThrow(PDOException::class, 'permission denied');
});

it('changes the passwords when it runs again, and keeps the data', function () {
    artisanOnNewServer(['db:prepare'])->throw();
    artisanOnNewServer(['migrate', '--database=pgsql_owner', '--force'])->throw();
    sql('keystone_app', "app's password", "insert into users (name, email, password) values ('Ada', 'ada@example.com', 'x')");

    $output = artisanOnNewServer(['db:prepare'], 'new password')->throw();

    expect(sql('keystone_app', 'new password', 'select name from users'))->toBe([['name' => 'Ada']])
        ->and(fn () => sql('keystone_app', "app's password", 'select 1'))->toThrow(PDOException::class)
        ->and($output->output())->not->toContain('new password');
});

it('refuses a missing password, and changes nothing', function () {
    $result = artisanOnNewServer(['db:prepare'], '');

    expect($result->successful())->toBeFalse()
        ->and($result->output())->toContain('DB_PASSWORD')
        ->and(sql('administrator', 'administrator', "select 1 from pg_roles where rolname like 'keystone_%'"))->toBe([]);
});

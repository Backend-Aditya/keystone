<?php

namespace App\Console\Commands;

use App\Database\ScramSha256;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Does on a managed server what docker/postgres/init.sql does locally. Keep the two the same.
 */
#[Signature('db:prepare')]
#[Description('Create the database roles, or change their passwords')]
class PrepareDatabase extends Command
{
    private const array CONNECTIONS = ['pgsql' => 'DB_PASSWORD', 'pgsql_owner' => 'DB_OWNER_PASSWORD', 'pgsql_relay' => 'DB_RELAY_PASSWORD'];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        foreach (self::CONNECTIONS as $connection => $variable) {
            if (blank(config("database.connections.{$connection}.password"))) {
                $this->components->error("Set {$variable}.");

                return self::FAILURE;
            }
        }

        $admin = DB::connection('pgsql_admin');
        $admin->transaction(fn () => $this->createRoles($admin));

        $owner = DB::connection('pgsql_owner');
        $owner->transaction(fn () => $this->grantAccess($owner));

        $this->components->info('The database is ready for the migrations.');

        return self::SUCCESS;
    }

    private function createRoles(Connection $admin): void
    {
        foreach (array_keys(self::CONNECTIONS) as $connection) {
            $name = config()->string("database.connections.{$connection}.username");
            $role = $this->quote($admin, $name);
            $exists = $admin->scalar('select 1 from pg_roles where rolname = ?', [$name]) === 1;

            // The hash instead of the password, because statements end up in logs and error messages.
            $hash = $admin->getPdo()->quote(ScramSha256::hash(config()->string("database.connections.{$connection}.password")));
            $admin->statement(($exists ? 'ALTER' : 'CREATE')." ROLE {$role} LOGIN PASSWORD {$hash} NOCREATEDB NOCREATEROLE");
        }

        $owner = config()->string('database.connections.pgsql_owner.username');
        $database = config()->string('database.connections.pgsql_admin.database');
        $currentOwner = $admin->scalar('select pg_get_userbyid(datdba) from pg_database where datname = ?', [$database]);

        if ($currentOwner !== $owner) {
            // Only a member of the new owner may give it something.
            $admin->statement("GRANT {$this->quote($admin, $owner)} TO CURRENT_USER WITH INHERIT TRUE, SET TRUE");
            $admin->statement("ALTER DATABASE {$this->quote($admin, $database)} OWNER TO {$this->quote($admin, $owner)}");
        }
    }

    private function grantAccess(Connection $owner): void
    {
        $app = $this->quote($owner, config()->string('database.connections.pgsql.username'));
        $relay = $this->quote($owner, config()->string('database.connections.pgsql_relay.username'));

        // The owner of the database already owns the schema "public".
        $owner->statement("GRANT USAGE ON SCHEMA public TO {$app}, {$relay}");
        $owner->statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$app}");
        $owner->statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$app}");
    }

    private function quote(Connection $connection, string $identifier): string
    {
        return $connection->getQueryGrammar()->wrap($identifier);
    }
}

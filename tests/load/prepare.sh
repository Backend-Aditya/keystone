#!/usr/bin/env bash
# Creates, migrates and fills the keystone_load database. Run it once, with docker compose running.
set -euo pipefail
cd "$(dirname "$0")/../.."

docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U postgres <<'SQL'
CREATE DATABASE keystone_load OWNER keystone_owner;
\connect keystone_load
ALTER SCHEMA public OWNER TO keystone_owner;
GRANT USAGE ON SCHEMA public TO keystone_app, keystone_relay;
ALTER DEFAULT PRIVILEGES FOR ROLE keystone_owner IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO keystone_app;
ALTER DEFAULT PRIVILEGES FOR ROLE keystone_owner IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO keystone_app;
SQL

DB_DATABASE=keystone_load php artisan migrate --database=pgsql_owner --force
php tests/load/seed.php

-- Local development and CI only. Passwords equal the role names.

-- Owns the schema and runs migrations. Not a superuser, so FORCE ROW LEVEL SECURITY applies to it too.
CREATE ROLE keystone_owner LOGIN PASSWORD 'keystone_owner' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;

-- The role the application connects as. Owns nothing and cannot bypass row-level security.
CREATE ROLE keystone_app LOGIN PASSWORD 'keystone_app' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;

-- Publishes events from the outbox. Migrations grant it the event tables and nothing else.
CREATE ROLE keystone_relay LOGIN PASSWORD 'keystone_relay' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;

-- Copies the whole server to the replica. Cannot run queries on tables.
CREATE ROLE keystone_replication LOGIN REPLICATION PASSWORD 'keystone_replication' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
SELECT pg_create_physical_replication_slot('replica');

CREATE DATABASE keystone OWNER keystone_owner;
CREATE DATABASE keystone_test OWNER keystone_owner;

\connect keystone
ALTER SCHEMA public OWNER TO keystone_owner;
GRANT USAGE ON SCHEMA public TO keystone_app, keystone_relay;
ALTER DEFAULT PRIVILEGES FOR ROLE keystone_owner IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO keystone_app;
ALTER DEFAULT PRIVILEGES FOR ROLE keystone_owner IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO keystone_app;

\connect keystone_test
ALTER SCHEMA public OWNER TO keystone_owner;
GRANT USAGE ON SCHEMA public TO keystone_app, keystone_relay;
ALTER DEFAULT PRIVILEGES FOR ROLE keystone_owner IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO keystone_app;
ALTER DEFAULT PRIVILEGES FOR ROLE keystone_owner IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO keystone_app;

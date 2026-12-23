# Keystone

A backend that many organisations (tenants) share. Each tenant has members, API clients and workspaces, and PostgreSQL itself keeps their data apart.

Built with PHP 8.5, Laravel 13, PostgreSQL 17, PgBouncer, Kafka (Redpanda locally) and Laravel Passport.

## Local setup

You need PHP 8.5 with `pdo_pgsql` and `rdkafka`, Composer, Node 22 and Docker.

```bash
docker compose up -d --wait   # PostgreSQL, PgBouncer and Redpanda
composer setup                # dependencies, .env, keys, migrations, assets
composer dev                  # server, queue worker and Vite
```

Run every check that CI runs with `composer ci:check`. The tests use the `keystone_test` database, so Docker must be running.

### Installing rdkafka

- **Linux:** `sudo apt install librdkafka-dev && pecl install rdkafka`
- **macOS:** `brew install librdkafka && pecl install rdkafka`
- **Windows:** download the build for your PHP version from [downloads.php.net](https://downloads.php.net/~windows/pecl/releases/rdkafka/). Put `php_rdkafka.dll` in PHP's `ext` folder and `librdkafka.dll` next to `php.exe`.

Then add `extension=rdkafka` to `php.ini`, unless `pecl` already did.

### Upgrading from milestone 1

The database role for the event relay is created only on a new Docker volume. If your volume is older, delete it with `docker compose down -v`, which **erases your local data**, or run this once to keep it:

```bash
docker compose exec -T postgres psql -U postgres <<'SQL'
CREATE ROLE keystone_relay LOGIN PASSWORD 'keystone_relay' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
\connect keystone
GRANT USAGE ON SCHEMA public TO keystone_relay;
\connect keystone_test
GRANT USAGE ON SCHEMA public TO keystone_relay;
SQL
```

Then copy the `DB_RELAY_*` and `KAFKA_*` lines from `.env.example` to your `.env`, and migrate with `php artisan migrate --database=pgsql_owner`.

## How tenants are isolated

- Every table with tenant data has row-level security, with `FORCE` so that it applies to the table's owner as well.
- The app connects as `keystone_app`, a role that owns no tables and cannot bypass those rules. Only migrations use the owner role.
- Each tenant request runs in one transaction that carries the tenant id as a transaction-local setting, which is safe with PgBouncer. Without it, queries return nothing.
- A request for a tenant you do not belong to gets the same 404 as one that does not exist.

`tests/Feature/TenantIsolationTest.php` calls every tenant route with another tenant's ids and checks that nothing is found or changed. New routes are included automatically.

## How events flow

```
API request ──> one transaction: the change + its event in `outbox`
                          │
              events:relay (one active at a time)
                          │
          Kafka topic keystone.tenant-events, keyed by tenant
             │                   │                    │
         activity              usage            notifications
       activity feed      counts per tenant    each member's inbox
```

- **Nothing is lost.** The event is saved in the same transaction as the change, so there is never one without the other. If Kafka is down, the API keeps working and the relay catches up later.
- **Nothing is applied twice.** Kafka can deliver an event again after a crash. Each consumer saves the event's id in the same transaction as its own changes, and skips ids it has seen.
- **Order is kept.** All events of a tenant go to the same partition, and only one relay publishes at a time.
- **One bad message does not block the rest.** After three retries it goes to `keystone.tenant-events.dlq`. If the database is unreachable, the consumer stops instead and starts again with the same event.

`tests/Feature/EventPipelineTest.php` crashes the relay and every consumer halfway, and checks that each event was applied exactly once.

Run each worker in its own terminal. In production, let a process manager restart them when they stop.

```bash
php artisan events:relay
php artisan events:consume activity
php artisan events:consume usage
php artisan events:consume notifications
php artisan schedule:work   # deletes old events every day; use cron in production
```

## API

All routes are under `/api/v1` and need a Passport token with the right scope. Users sign in through the authorization code flow with PKCE. Machines use client credentials, created by a tenant's owner or admin under `/tenants/{tenant}/api-clients`.

Run `php artisan route:list --path=api` to see every route.

## Status

- [x] Milestone 1: modules, tenancy, row-level security and Passport
- [x] Milestone 2: outbox, Kafka relay, safe consumers, read models and notifications
- [ ] Milestone 3: OpenAPI spec, rate limits, usage metering and audit log
- [ ] Milestone 4: Octane with FrankenPHP, caching, read replica and state-leak tests
- [ ] Milestone 5: OpenTelemetry, dashboards, service-level objectives and load tests
- [ ] Milestone 6: Terraform for AWS, blue-green releases and zero-downtime migrations
- [ ] Milestone 7: architecture diagram, decision records and demo

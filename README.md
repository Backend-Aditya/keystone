# Keystone

A backend that many organisations (tenants) share. Each tenant has members, API clients and workspaces, and PostgreSQL itself keeps their data apart.

Built with PHP 8.5, Laravel 13, PostgreSQL 17, PgBouncer, Kafka (Redpanda locally), Redis and Laravel Passport.

## Local setup

You need PHP 8.5 with `pdo_pgsql`, `rdkafka` and `redis`, Composer, Node 22 and Docker.

```bash
docker compose up -d --wait   # PostgreSQL and its replica, PgBouncer, Redpanda and Redis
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

### Upgrading from milestone 2

1. Start Redis with `docker compose up -d --wait`.
2. Copy the `REDIS_*` and `AUDIT_KEY` lines from `.env.example` to your `.env`.
3. Migrate with `php artisan migrate --database=pgsql_owner`.
4. Start the new `audit` worker. It begins with the oldest event that Kafka still holds.

API clients must be updated too: error bodies now follow JSON:API, lists return 50 items at a time, and the `cursor` parameter is now `page[cursor]`.

### Upgrading from milestone 3

The replica copies the primary through a role and a replication slot, which are created only on a new Docker volume. To keep an older volume, run this once:

```bash
docker compose up -d --wait postgres
docker compose exec -T postgres psql -U postgres <<'SQL'
CREATE ROLE keystone_replication LOGIN REPLICATION PASSWORD 'keystone_replication' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
SELECT pg_create_physical_replication_slot('replica');
SQL
docker compose up -d --wait
```

Then copy the `DB_REPLICA_*` lines from `.env.example` to your `.env`.

### Running the production image

```bash
docker compose --profile app up -d --build --wait app   # http://127.0.0.1:8090
```

It serves the app with [Laravel Octane](https://laravel.com/docs/octane) on FrankenPHP. The same image runs every worker: give it an Artisan command, such as `events:relay`. `composer dev` still uses PHP's own server, because Octane cannot run FrankenPHP on Windows.

| Variable                    | Default | Meaning                                           |
| --------------------------- | ------- | ------------------------------------------------- |
| `APP_PORT`                  | 8090    | Port on your machine                              |
| `OCTANE_WORKERS`            | 8       | Requests handled at the same time                 |
| `OCTANE_MAX_REQUESTS`       | 500     | Requests before a worker is replaced              |
| `OCTANE_MAX_EXECUTION_TIME` | 30      | Seconds a request may take                        |
| `TENANT_CACHE_SECONDS`      | 60      | How long tenant values are cached; 0 turns it off |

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
             │                 │                 │                 │
         activity            usage         notifications         audit
      activity feed    counts per tenant   members' inboxes   tamper-evident log
```

- **Nothing is lost.** The event is saved in the same transaction as the change, so there is never one without the other. If Kafka is down, the API keeps working and the relay catches up later.
- **Nothing is applied twice.** Kafka can deliver an event again after a crash. Each consumer saves the event's id in the same transaction as its own changes, and skips ids it has seen.
- **Order is kept.** All events of a tenant go to the same partition, and only one relay publishes at a time.
- **One bad message does not block the rest.** After three retries it goes to `keystone.tenant-events.dlq`. If the database is unreachable, the consumer stops instead and starts again with the same event. After fixing the cause, `php artisan events:replay-dead-letters` sends the failed events again. Consumers that already applied one skip it.

`tests/Feature/EventPipelineTest.php` crashes the relay and every consumer halfway, and checks that each event was applied exactly once.

Run each worker in its own terminal. In production, let a process manager restart them when they stop.

```bash
php artisan events:relay
php artisan events:consume activity
php artisan events:consume usage
php artisan events:consume notifications
php artisan events:consume audit
php artisan schedule:work   # stores request counts, checks the audit log, deletes old events; use cron in production
```

When you add an event type, deploy the consumers before the code that records it.

## Performance

**Workers keep the app in memory** between requests, so nothing of one request may remain for the next. `tests/Feature/WorkerStateTest.php` sends different users and tenants through one worker, also after failed requests. `tests/Octane` tests the real server while its workers are replaced, its database connections are lost and requests run out of time. To run it:

```bash
APP_DB_DATABASE=keystone_test OCTANE_WORKERS=1 OCTANE_MAX_REQUESTS=20 OCTANE_MAX_EXECUTION_TIME=3 \
    docker compose --profile app up -d --build --wait app
OCTANE_URL=http://127.0.0.1:8090 vendor/bin/pest tests/Octane
```

**The cache** holds each tenant's plan and the first pages of its workspace list in Redis. A change clears them as soon as it is committed. If a read overlaps the change, the old value can come back, but for 60 seconds at most. Who has access is never cached. Without Redis, everything is read from the database.

**The replica** answers the activity feed, usage and audit log. It is usually well under a second behind. If it does not answer within about 2 seconds, the primary does, and the replica is left alone for 30 seconds.

A replica that was stopped for long can no longer catch up, and `docker compose ps` shows it as unhealthy. Copy it again:

```bash
docker compose rm --stop --force postgres-replica
docker volume rm keystone_replica-data
docker compose exec -T postgres psql -U postgres -c "SELECT pg_drop_replication_slot('replica')" -c "SELECT pg_create_physical_replication_slot('replica')"
docker compose up -d --wait
```

### Results

Reads of tenants, workspaces and activity over 50 tenants, from 16 clients that never pause. The median of three runs of 20 seconds, with 8 threads or workers each:

| Mode                      | Requests per second | Median time | 95th percentile |
| ------------------------- | ------------------- | ----------- | --------------- |
| Without Octane            | 235                 | 65 ms       | 89 ms           |
| Octane, without the cache | 361                 | 42 ms       | 62 ms           |
| Octane, with the cache    | 413                 | 35 ms       | 57 ms           |

None of the 60,297 requests failed. The load generator, the app and all databases shared one laptop (Intel i5-12500H, Docker Desktop on Windows), so compare the rows with each other and not with a real server.

To repeat it, create a `keystone_load` database with the same grants as in `docker/postgres/init.sql`, then:

```bash
DB_DATABASE=keystone_load php artisan migrate --database=pgsql_owner
php tests/load/seed.php
APP_DB_DATABASE=keystone_load docker compose --profile app up -d --build --wait app
docker run --rm --network keystone_default -v "$PWD/tests/load:/load:ro" -e BASE_URL=http://app:8000 grafana/k6 run /load/tenant-reads.js
```

`tests/load/classic.yaml` starts the same image without Octane.

## API

All routes are under `/api/v1` and need a Passport token with the right scope. Users sign in through the authorization code flow with PKCE. Machines use client credentials, created by a tenant's owner or admin under `/tenants/{tenant}/api-clients`.

`openapi.yaml` describes every route, and the API serves it at `/api/v1/openapi.yaml`. The tests check every API response against it, so it cannot fall behind the code.

- **Format:** requests are plain JSON. Responses and errors follow [JSON:API 1.1](https://jsonapi.org/format/).
- **Lists** return 50 items. Ask for up to 100 with `page[size]`, and follow `links.next` for more.

### Plans and rate limits

Everyone in a tenant shares one limit, set by its plan:

| Plan         | Requests per minute |
| ------------ | ------------------- |
| `free`       | 60                  |
| `pro`        | 600                 |
| `enterprise` | 6,000               |

There is no billing yet, so change a plan with `php artisan tenants:plan {tenant} {plan}`.

Responses state what is left in the `RateLimit` and `RateLimit-Policy` headers, which follow an IETF draft that is not final. A request over the limit gets a 429 with `Retry-After`.

Redis counts the requests, and `usage:flush` stores the totals in PostgreSQL every minute. The usage endpoint shows them for today and this month. If Redis is down, the API keeps working, but it neither limits nor counts requests.

### Audit log

Owners, admins and API clients can read the log of every change at `/tenants/{tenant}/audit-log`. It remains in the database after the tenant is deleted, although the API can no longer show it.

Each entry holds a hash of its content and of the entry before it, signed with `AUDIT_KEY`. Changing, removing or reordering entries breaks the chain, and `php artisan audit:verify` reports where. It runs every day and logs a critical error if a chain is broken.

- **Use a long random `AUDIT_KEY` in production, and never change it.** Older entries would no longer verify.
- **The log alone cannot show that its newest entries were cut off.** `audit:verify` prints the length and last hash of each log. Store them somewhere else to compare later.

## Status

- [x] Milestone 1: modules, tenancy, row-level security and Passport
- [x] Milestone 2: outbox, Kafka relay, safe consumers, read models and notifications
- [x] Milestone 3: OpenAPI spec, rate limits, usage metering and audit log
- [x] Milestone 4: Octane with FrankenPHP, caching, read replica and state-leak tests
- [ ] Milestone 5: OpenTelemetry, dashboards, service-level objectives and load tests
- [ ] Milestone 6: Terraform for AWS, blue-green releases and zero-downtime migrations
- [ ] Milestone 7: architecture diagram, decision records and demo

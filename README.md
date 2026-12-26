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

### Upgrading from milestone 4

Migrate **before** you start the new version, because every change now saves a trace id with its event:

```bash
php artisan migrate --database=pgsql_owner
```

### Upgrading from milestone 5

```bash
php artisan migrate --database=pgsql_owner
php artisan usage:recount   # repairs the counts of tenants that are older than milestone 2
```

### Running the production image

```bash
docker compose --profile app up -d --build --wait   # http://127.0.0.1:8090
```

This starts the web server, [Laravel Octane](https://laravel.com/docs/octane) on FrankenPHP, and every worker from the same image. Add `app` to the command to start only the web server. `composer dev` still uses PHP's own server, because Octane cannot run FrankenPHP on Windows.

| Variable                    | Default | Meaning                                           |
| --------------------------- | ------- | ------------------------------------------------- |
| `APP_PORT`                  | 8090    | Port on your machine                              |
| `OCTANE_WORKERS`            | 8       | Requests handled at the same time                 |
| `OCTANE_MAX_REQUESTS`       | 500     | Requests before a worker is replaced              |
| `OCTANE_MAX_EXECUTION_TIME` | 30      | Seconds a request may take                        |
| `TENANT_CACHE_SECONDS`      | 60      | How long tenant values are cached; 0 turns it off |
| `TELEMETRY_ENABLED`         | false   | Send traces, logs and metrics                     |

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

`docker compose --profile app up` runs the workers for you. To run them without it, give each its own terminal. In production, let a process manager restart them when they stop.

```bash
php artisan events:relay
php artisan events:consume activity
php artisan events:consume usage
php artisan events:consume notifications
php artisan events:consume audit
php artisan schedule:work   # stores request counts, checks the audit log, deletes old events; use cron in production
```

When you add an event type, deploy the consumers before the code that records it.

## Monitoring

```bash
TELEMETRY_ENABLED=true docker compose --profile app --profile monitoring up -d --build --wait
```

Grafana is then at <http://127.0.0.1:3000>, with the Keystone dashboard as its home page. It needs about 1.5 GB of memory. Traces are in Tempo, logs in Loki and metrics in Prometheus, all kept on your machine.

**One trace follows a change** from the API request through the relay and Kafka to all four consumers. The `outbox` stores the trace id with the event, so this also works when the relay is hours late. A caller can send its own `traceparent` header to continue its trace.

**Secrets are removed before anything is sent:** query strings, tokens, passwords, email addresses, IP addresses, database values and Redis arguments. If the collector does not answer within a second, the app stops trying for 30 seconds.

**Telemetry is not free.** It goes out after the response, but the worker is busy until then, so under full load the next request waits. With 8 clients that never pause, 4 workers and Grafana on the same laptop, the medians of three runs were:

| Telemetry | Median time | 95th percentile |
| --------- | ----------- | --------------- |
| Off       | 31 ms       | 89 ms           |
| On        | 45 ms       | 117 ms          |

With a single client it adds about 2 ms. To measure it yourself, start the `monitoring` profile and run `AFTER_TELEMETRY=true bash tests/load/compare.sh keystone-app keystone-app`.

### Objectives

Over 30 days, health checks not counted:

- 99.9% of API requests end without a server error.
- 95% of API requests take less than 250 ms.

### Alerts

They appear on the dashboard and in Grafana's alert list. No messages are sent yet.

| Alert                                    | Meaning                                            | Do first                                                         |
| ---------------------------------------- | -------------------------------------------------- | ---------------------------------------------------------------- |
| `ApiErrorsBurnFast`, `ApiErrorsBurnSlow` | Errors would use up the 30 days' budget early      | Open a failed trace in Tempo                                     |
| `ApiSlownessBurnFast`, `…BurnSlow`       | The same for slow requests                         | Compare the spans of a slow trace; check the databases           |
| `EventsNotPublished`                     | An event has waited over two minutes               | Check Kafka, then the relay's log                                |
| `RelayMissing`                           | The relay is stopped, or cannot reach its database | `docker compose --profile app up -d relay`                       |
| `ConsumerBehind`                         | Over 1,000 events wait for one consumer            | Check that consumer's log                                        |
| `EventRejected`                          | A consumer could not apply an event                | Fix the cause, then run `php artisan events:replay-dead-letters` |

The rules are in `docker/monitoring/rules.yaml`. `docker/monitoring/test.sh` tests them.

## Performance

**Workers keep the app in memory** between requests, so nothing of one request may remain for the next. `tests/Feature/WorkerStateTest.php` sends different users and tenants through one worker, also after failed requests. `tests/Octane` tests the real server while its workers are replaced, its database connections are lost and requests run out of time. To run it:

```bash
APP_DB_DATABASE=keystone_test OCTANE_WORKERS=1 OCTANE_MAX_REQUESTS=20 OCTANE_MAX_EXECUTION_TIME=3 \
    TELEMETRY_ENABLED=true OTEL_EXPORTER_OTLP_ENDPOINT=http://app:4318 \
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

To repeat it:

```bash
bash tests/load/prepare.sh   # once: creates and fills the keystone_load database
APP_DB_DATABASE=keystone_load docker compose --profile app up -d --build --wait app
docker run --rm --network keystone_default -v "$PWD/tests/load:/load:ro" -e BASE_URL=http://app:8000 grafana/k6 run /load/tenant-reads.js
```

`tests/load/classic.yaml` starts the same image without Octane.

**Every pull request is load tested** against its base branch. Both images run side by side and each client alternates between them, so whatever else the machine does slows down both. The check fails if the 95th percentile gets over 20% and over 5 ms worse, or if a request fails. To compare two images yourself:

```bash
bash tests/load/compare.sh keystone-app:before keystone-app:after
```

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
- **The log alone cannot show that its newest entries were cut off.** `audit:verify` logs the length and last hash of each log every day. Where logs are kept outside the database, as on AWS, an entry that is missing later shows up as a shorter log.

## Changing the database without downtime

During a release the old and the new version use the same database, so a migration must never break the version that is running. `tests/Feature/MigrationSafetyTest.php` checks every new migration for unsafe statements, and each pull request runs the image of its base branch on the new schema.

Remove or rename a column in three releases:

1. Add the new column, which must be nullable or have a default. Write both, and read the old one.
2. Copy the old values in batches, and read the new column.
3. Drop the old column. Name the release that stopped using it in the migration's constant `UNUSED_SINCE`.

- **Build indexes with `CREATE INDEX CONCURRENTLY`** and `$withinTransaction = false`. See the index on `outbox.published_at`.
- **A migration gives up after 5 seconds** if it cannot lock a table, because every request would wait behind it. Run it again later.

## Running on AWS

> [!IMPORTANT]
> **None of this has run on real AWS yet.** The Terraform code is validated and tested against made-up AWS answers, and the release script against a fake AWS command line. Expect to fix details the first time.

```
                    visitors
                       │ HTTPS
                  CloudFront
                       │ private connection
        ┌──────────────┼─ VPC ─────────────────────────────┐
        │   internal load balancer                         │
        │        │ blue or green                           │
        │   web tasks       relay, 4 consumers, scheduler  │   ECS Fargate, each task with its own secrets
        │        └───────┬──────────┘                      │
        │   PostgreSQL ──┼── Valkey ── Kafka (MSK)         │   no route to the internet
        └──────────────────────────────────────────────────┘
```

`infra/modules/keystone` describes one environment. **Staging** is small and easy to destroy. **Production** adds a second zone, a read replica, protection against deletion and 14 days of backups.

### Creating an environment

**This costs money.** Staging costs roughly $0.40 per hour in Mumbai, or $10 a day, estimated from list prices in December 2026. Production costs several times as much. You get an email when half of the monthly budget of $50 is spent.

You need Docker and AWS credentials in `~/.aws`. Terraform makes up the passwords and keys, and writes them only to AWS Secrets Manager: they are in no file, plan or state.

```bash
# Once per AWS account: the state's bucket, the image registry and GitHub's sign-in
infra/terraform.sh bootstrap init
infra/terraform.sh bootstrap apply

export STATE_BUCKET=...             # printed by the last command
export TF_VAR_alarm_email=...       # receives alarms, after you confirm a message from AWS
infra/terraform.sh environments/staging init
infra/terraform.sh environments/staging apply    # takes about 40 minutes, mostly for Kafka
```

Then create the environment `staging` in the settings of the GitHub repository, with the variables `AWS_ROLE` (`deployer_role`), `APP_URL` (`url`) and `AWS_REGION`. Allow only the branch `main` to use it: AWS refuses every other branch as well. For production, also **add required reviewers**, and then set the repository variable `PRODUCTION_ENABLED` to `true`.

Mails, such as those that confirm an address, only appear in the log until you configure a mail service.

### Releasing

Start the workflow **deploy** on GitHub. It accepts only commits on `main` whose tests passed. There are no AWS keys on GitHub: AWS trusts this repository's environments for the length of one release.

1. The image is built once. Production later gets exactly the image that staging ran.
2. The migrations run. If they fail, nothing else happens.
3. The workers are replaced, so that they know a new event before the first one is sent.
4. The new web version starts beside the old one, and gets all traffic once it is healthy. The old one stays ready for 5 minutes, or 15 in production.

**Rolling back:** AWS returns to the old version by itself if the new one does not become healthy, or if server errors or slow answers raise an alarm while the old one is ready. The workflow then ends red. The workers keep the new version, which is safe because both versions understand the same schema and events. To go back later, revert the commit and release again. Migrations are never undone.

**New settings from Terraform** are used from the next release on. Start it with `force` if the version stays the same.

### Destroying it

```bash
infra/terraform.sh environments/staging destroy
```

This deletes staging's data for good. The bucket and the registry of `bootstrap` remain, and cost a few cents a month.

## Status

- [x] Milestone 1: modules, tenancy, row-level security and Passport
- [x] Milestone 2: outbox, Kafka relay, safe consumers, read models and notifications
- [x] Milestone 3: OpenAPI spec, rate limits, usage metering and audit log
- [x] Milestone 4: Octane with FrankenPHP, caching, read replica and state-leak tests
- [x] Milestone 5: OpenTelemetry, dashboards, service-level objectives and load tests
- [x] Milestone 6: Terraform for AWS, blue-green releases and zero-downtime migrations (not yet run on real AWS)
- [ ] Milestone 7: architecture diagram, decision records and demo

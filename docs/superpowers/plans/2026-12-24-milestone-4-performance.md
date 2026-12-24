# Milestone 4: Performance Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Serve the API from long-lived FrankenPHP workers without leaking state between requests, take read load off the primary database, and publish measured results.

**Architecture:** The app runs under Laravel Octane in a Docker image. Redis caches a few hot, tenant-scoped reads, tagged per tenant and cleared after every committed tenant write. Reports that already lag behind (activity, usage, audit log) are read from a streaming replica, under the same row-level security.

**Tech Stack:** laravel/octane 2.28, FrankenPHP 1.14.2 (PHP 8.5), Redis 8.12, PostgreSQL 17 streaming replication, k6.

**Spec:** the Keystone build plan (kept outside this repository), milestone 4 ("Octane with FrankenPHP, caching, read replica, state-leak tests. Performance work, with measured results").

## Global Constraints

- Request state lives in `scoped` bindings, never in statics or singletons.
- Access is never cached: tokens, memberships, roles and API client revocation are read from the primary on every request.
- Tenant data is reachable only through `TenantContext`, on every connection. The replica connects as `keystone_app`.
- If Redis or the replica is down, requests still succeed.
- The image contains no secrets: no `.env`, no Passport keys, nothing that Git ignores.
- `php artisan serve` keeps working for development on Windows.

## Decisions

1. **FrankenPHP runs in Docker.** Octane has no FrankenPHP binary for Windows. The service is in a compose profile, `app`, so `docker compose up` does not start it.
2. **One image for the server and the workers**, with `pdo_pgsql`, `redis`, `rdkafka`, `pcntl` and `opcache`. Milestone 6 deploys it.
3. **Workers recycle after 500 requests** (Octane's default), set with `OCTANE_MAX_REQUESTS`.
4. **Two things are cached, for 60 seconds at most:** the tenant's plan, which every tenant request reads, and pages of the workspace list. Values are plain arrays and strings, because `cache.serializable_classes` is off.
5. **The tag `tenant:{id}` is cleared after commit** by `TenantEvents::record()`, which every tenant write already calls. A read that overlaps a write can put the old value back, so a cached value may be up to 60 seconds old. That is why access is not cached.
6. **Cached values are always read from the primary**, or a lagging replica could refill the cache with old data.
7. **Only activity, usage and the audit log use the replica.** They are already behind, because Kafka consumers write them. Notifications stay on the primary, so that a message marked as read does not come back.
8. **No `DB_REPLICA_HOST` means no replica:** those reads use the primary. If the replica fails, the request falls back to the primary and the error is logged.
9. **The app connects to the replica directly**, without a second PgBouncer. Each Octane worker holds one connection.
10. **Results compare the same image** in classic mode (a new application per request) and worker mode, with the cache on and off. If the cache does not help, the README says so.

## Review Focus

1. **A request throws, or runs out of time, inside a tenant transaction; then another tenant uses the same worker.** Expected: no open transaction, tenant setting, user or role is left over. (Task 2)
2. **Someone is removed from a tenant, or an API client is revoked, while data is cached.** Expected: their next request gets a 404. (Task 3)
3. **The replica is far behind, or unreachable.** Expected: older report data, or an answer from the primary within 2 seconds. Never an error. (Task 4)
4. **PostgreSQL or PgBouncer restarts while workers hold connections.** Expected: at most one failed request per worker, then recovery without a restart. (Task 5)
5. **A worker recycles while requests are in progress.** Expected: no failed requests. (Task 5)

## File Structure

```
Dockerfile, .dockerignore                              the image
config/octane.php                                      server, listeners, recycling
app/Modules/Tenancy/
  Contracts/TenantCache.php                            remember() for the active tenant, forget() after commit
  Contracts/ReportReads.php                            runs a read on the replica, in the active tenant
  Services/{RedisTenantCache,ReplicaReportReads}.php
docker/postgres/{pg_hba.conf,replica.sh}               streaming replication
tests/Octane/ServerTest.php                            runs against a real server, only when OCTANE_URL is set
tests/Feature/WorkerStateTest.php                      two users on one worker, in process
tests/load/tenant-reads.js                             the k6 script behind the published numbers
```

---

### Task 1: The image and Octane

**Files:** Create `Dockerfile`, `.dockerignore`, `config/octane.php`. Modify `composer.json`, `compose.yaml`, `.gitignore` (`public/frankenphp-worker.php`).

**Interfaces:**
- Produces: `docker compose --profile app up -d --wait`, which serves the app on `http://127.0.0.1:8080`

- [ ] **Step 1:** `composer require laravel/octane:^2.28`, and publish its config with `server` set to `frankenphp`.
- [ ] **Step 2:** Write the image from `dunglas/frankenphp:1.14.2-php8.5`: a Node stage for the assets, `composer install --no-dev`, a non-root user, and a health check on `/up`. `.dockerignore` lists what is allowed in, not what is kept out.
- [ ] **Step 3:** Add the `app` service: profile `app`, Passport keys mounted read-only, hosts pointing at the other services.
- [ ] **Step 4: Verify the contents.** Run `docker run --rm --entrypoint sh <image> -c 'ls -a; ls storage'`. Expected: no `.env`, no `oauth-*.key`, no `docs`, no `keystone-build-plan.md`.
- [ ] **Step 5: Verify the server.** Expected: `/up` returns 200, `/api/v1/openapi.yaml` returns the document, and `/login` renders with its assets.
- [ ] **Step 6:** Run the full suite. Expected: PASS. Commit `feat: serve the app with Octane and FrankenPHP`.

### Task 2: Prove that nothing leaks between requests

**Files:** Create `tests/Feature/WorkerStateTest.php`. Modify whatever the tests expose.

**Interfaces:**
- Consumes: `Laravel\Octane\Testing\Fakes\{FakeClient,FakeWorker}`
- Produces: `onOneWorker(Request ...$requests): list<Response>` in `tests/Pest.php`

- [ ] **Step 1: Write the tests**, each sending its requests through one worker:
  - Alice reads tenant A, Bob reads tenant B, then Alice again: each sees only their own tenant, user and rate limit headers.
  - Alice reads A, then an anonymous request: 401. Then Bob asks for A: 404.
  - A machine client's request, then a member's: the member gets 403 where only owners and machines may pass.
  - A request that throws inside the tenant transaction, then Bob's: he succeeds, `DB::transactionLevel()` is 0, and `current_setting('app.tenant_id', true)` is empty.
  - Two web sessions, one after the other: the shared Inertia props hold the right user.
- [ ] **Step 2: Prove the tests can fail.** Bind `CurrentTenantAccess` as a singleton and remove its `clear()`. Expected: FAIL. Restore it.
- [ ] **Step 3: Add an architecture test:** no static properties in `app`, and no `singleton()` except `TenantEventHandlers`.
- [ ] **Step 4:** Fix what fails. Run the file. Expected: PASS. Commit `test: prove that workers keep no state between requests`.

### Task 3: Cache per tenant

**Files:** Create `TenantCache`, `RedisTenantCache`, `tests/Feature/Modules/Tenancy/TenantCacheTest.php`. Modify `OutboxTenantEvents`, `LimitTenant`, `WorkspaceController`, `config/database.php`, `config/cache.php`.

**Interfaces:**
- Produces: `TenantCache::remember(string $key, Closure $read): array|string|int` and `TenantCache::forget(): void`, both for the active tenant

- [ ] **Step 1: Write the failing tests:**
  - A second read of the plan, and of a workspace page, runs no query for it.
  - Every write that records an event clears the tenant's cache, and no other tenant's.
  - A write that is rolled back clears nothing. The cache is cleared after the commit, not before.
  - Two tenants with the same key never see each other's value.
  - Removing a member and revoking an API client take effect on the next request, with a warm cache.
  - `tenants:plan` changes the limit on the next request.
  - With Redis unreachable, reads and writes succeed and the error is reported.
- [ ] **Step 2: Run them.** Expected: FAIL, class not found.
- [ ] **Step 3: Implement** with `Cache::tags(["tenant:{$id}"])` on a separate Redis connection with 0.5 second timeouts, as `limits` has. Page keys include the size, the cursor and the host. Schedule `cache:prune-stale-tags` hourly.
- [ ] **Step 4:** Run the file, then `PaginationTest`, `RateLimitTest` and `TenantIsolationTest`. Expected: PASS. Commit `feat: cache hot reads per tenant`.

### Task 4: Read reports from a replica

**Files:** Create `docker/postgres/pg_hba.conf`, `docker/postgres/replica.sh`, `ReportReads`, `ReplicaReportReads`, `tests/Feature/Modules/Tenancy/ReportReadsTest.php`. Modify `compose.yaml`, `docker/postgres/init.sql`, `config/database.php`, and the activity, usage and audit controllers.

**Interfaces:**
- Produces: `ReportReads::run(Closure $read): mixed`, where `$read` receives the connection name

- [ ] **Step 1: Set up replication.** A `keystone_replication` role that can only replicate, a replica that copies the primary on first start, port 5433, and `max_slot_wal_keep_size=1GB` so that a stopped replica cannot fill the disk.
- [ ] **Step 2: Write the failing tests**, with committed rows that are cleaned up by hand:
  - A row written on the primary appears through `ReportReads`, and the query ran on a server where `pg_is_in_recovery()` is true.
  - Another tenant's rows are invisible there, and a query without a tenant returns none.
  - Writes there fail.
  - Without `DB_REPLICA_HOST`, and with an unreachable one, the primary answers within 2 seconds. The second case is reported.
- [ ] **Step 3: Run them.** Expected: FAIL. Implement: open a transaction on `pgsql_replica`, set `app.tenant_id` as `PostgresTenantContext` does, and connect with a 1 second timeout. The rest of the suite leaves `DB_REPLICA_HOST` empty, because uncommitted test data never reaches a replica.
- [ ] **Step 4:** Run the file and the Notifications tests. Expected: PASS. Commit `feat: read reports from a replica`.

### Task 5: Test the real server

**Files:** Create `tests/Octane/ServerTest.php`. Modify `.github/workflows/tests.yml`, `phpunit.xml`.

- [ ] **Step 1: Write the tests** against `OCTANE_URL`, with one worker and `OCTANE_MAX_REQUESTS=20`:
  - 100 requests that alternate between two users: every response belongs to its caller, none fails, and the worker was replaced at least 4 times.
  - After `pg_terminate_backend` on the app's connections, the second request succeeds.
  - After a request that exceeds the time limit, the next user gets their own data.
- [ ] **Step 2:** Run them locally against the image. Fix what fails.
- [ ] **Step 3:** Add a CI step that builds the image and runs them. Commit `test: check the real server for leaks and recovery`.

### Task 6: Measure, and document the milestone

**Files:** Create `tests/load/tenant-reads.js`. Modify `README.md`, local `CLAUDE.md`.

- [ ] **Step 1:** Write the k6 script: one minute of tenant reads over 50 enterprise tenants, reporting requests per second, p50, p95 and errors.
- [ ] **Step 2:** Run it three times each for classic mode, worker mode, and worker mode without the cache. Take the median. Expected: 0 failed requests.
- [ ] **Step 3: README:** running the image, the cache and how old it can be, the replica and its upgrade steps, and the results with the machine they came from. Say that client and server shared one machine. Tick milestone 4.
- [ ] **Step 4:** Run the full suite and `composer ci:check`. Expected: exit 0. Commit `docs: document milestone 4, with results`.

## Not in this milestone

- Traces, dashboards, and k6 as a gate in CI: milestone 5.
- Deploying the image, and running several servers: milestone 6.
- Octane's concurrent tasks, ticks and tables. They need Swoole.

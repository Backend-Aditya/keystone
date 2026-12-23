# Keystone Milestone 2: Reliable Events Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every tenant write publishes an event through Kafka that is never lost and never applied twice, and consumers build an activity feed, usage counts and notifications from those events.

**Architecture:** A write saves its event to an `outbox` table in the same transaction. One relay process publishes the outbox to Kafka in order. Each consumer runs in the event's tenant context and records the event id in the same transaction as its own writes, so a repeated message does nothing.

**Tech Stack:** Redpanda (Kafka API), `mateusjunges/laravel-kafka` 3, `ext-rdkafka` 6, PostgreSQL 17, Laravel 13, Pest 5.

**Spec:** the Keystone build plan (kept outside this repository), milestone 2 ("outbox, Kafka relay, safe consumers, read models").

## Decisions to review

1. **The outbox and the consumer runner live in Tenancy.** Every event belongs to a tenant, and this keeps the four modules and the one-way dependencies. Notifications depends on Tenancy only.
2. **Notifications owns all three read models:** activity feed, usage and in-app notifications. It never imports Workspaces; it knows events by name.
3. **A third database role, `keystone_relay`.** The relay must read every tenant's outbox, which row-level security forbids to the app role. The new role can touch only `outbox` and `processed_events`, and nothing else.
4. **One active relay at a time,** guarded by a PostgreSQL advisory lock. Extra copies wait as standbys. Parallel relays would break event order.
5. **Usage means counts of members, workspaces and API clients.** Metering of API calls is milestone 3.
6. **Notifications are in-app only.** No email yet. Two kinds: you were added to a tenant, and your role changed.
7. **Counts start from zero events.** There is no production data, so tenants created before this milestone are not backfilled.
8. **New dependencies:** `mateusjunges/laravel-kafka`, the `rdkafka` PHP extension, the Redpanda image.

## Global Constraints

- "Every write saves its event to an outbox table in the same database transaction. A relay worker publishes the outbox to Kafka, and consumers record each event id so a repeated message does nothing."
- "Reporting uses read models (usage per tenant, activity feed) built by consumers, so heavy reads never hit the write tables."
- "Integration tests run against real Postgres, Redis and Kafka in Docker." (Redis arrives in milestone 3.)
- Topic `keystone.tenant-events`, dead letters `keystone.tenant-events.dlq`. The message key is the tenant id, so one tenant's events stay in order.
- Envelope: `{id, type, version: 1, tenant_id, occurred_at, actor: {type, id}, subject_id, data}`. `id` is a UUID. `occurred_at` is ISO 8601 in UTC with microseconds.
- Events never contain secrets, tokens or email addresses. Users appear by id only.
- Consumer groups are `keystone.activity`, `keystone.usage` and `keystone.notifications`. They start at `earliest`; the package default, `latest`, would skip events published before a group first runs.
- Producer options: `acks=all`, `enable.idempotence=true`.
- All milestone 1 rules still apply: `RowLevelSecurity::enable`, `scoped` bindings, migrations as `pgsql_owner`, `JsonApiResource`, factories under `Database\Factories\Modules`, Pint before each commit.

## Event catalogue

| Type | subject_id | data |
|---|---|---|
| `tenant.created`, `tenant.deleted` | tenant | `name` |
| `member.added` | membership | `user_id`, `role` |
| `member.role_changed` | membership | `user_id`, `role`, `previous_role` |
| `member.removed` | membership | `user_id` |
| `api_client.created`, `api_client.revoked` | API client | `name` |
| `workspace.created`, `workspace.deleted` | workspace | `name`, `slug` |
| `workspace.renamed` | workspace | `name`, `previous_name` |

An update that changes nothing records no event. Creating a tenant records `tenant.created` and then `member.added` for its owner.

## Review Focus

1. **A user deletes their account.** The database cascade removes memberships without passing a controller, so counts would drift. Expected: one `member.removed` per tenant, and none if the deletion is refused. (Task 2)
2. **An event arrives after its tenant or user was deleted.** Foreign keys would fail and look like a poison message. Expected: skipped quietly. (Tasks 4 and 6)
3. **PostgreSQL goes down while a consumer runs.** Expected: the consumer stops without committing the message. Healthy events must not go to the dead letter topic. (Task 4)
4. **Kafka goes down.** Expected: API writes still succeed, the outbox grows, and the relay catches up in order. (Task 3)
5. **One message can never be processed.** Expected: three retries, then the dead letter topic, and later events continue. (Task 4)

## File Structure

```
compose.yaml, docker/postgres/init.sql     Redpanda service, keystone_relay role
config/kafka.php, config/database.php      broker settings, pgsql_relay connection
app/Modules/Tenancy/
  Contracts/{TenantEvents,TenantEvent,TenantEventType,TenantEventHandler,TenantEventHandlers}.php
  Events/{OutboxTenantEvents,OutboxRelay,IdempotentEventRunner,HandlerRegistry}.php
  Console/{RelayEvents,ConsumeEvents,PruneEvents}.php
app/Modules/Notifications/
  Consumers/{RecordActivity,CountUsage,NotifyMembers}.php
  Models/{ActivityEntry,TenantUsage,Notification}.php
  Http/, Policies/, Database/Migrations/, NotificationsServiceProvider.php, routes.php
```

---

### Task 1: Kafka runtime

**Files:** Modify `compose.yaml`, `docker/postgres/init.sql`, `config/database.php`, `.env.example`, `phpunit.xml`, `.github/workflows/tests.yml`, `composer.json`. Create `config/kafka.php`. Test: `tests/Feature/KafkaConnectionTest.php`, `tests/Feature/DatabaseRoleTest.php`.

**Interfaces:** Produces the `pgsql_relay` connection (role `keystone_relay`, port 5432, not through PgBouncer), `KAFKA_BROKERS=localhost:19092`, and config `kafka.topics.tenant_events` and `kafka.topics.dead_letters`.

- [ ] **Step 1:** Install `rdkafka` 6.0.5 for PHP 8.5 NTS x64 and enable it in `php.ini`. Run `php -m`; expected: `rdkafka` is listed.
- [ ] **Step 2: Write failing tests.** `publishes a message and consumes it again` round-trips a random body through a uniquely named topic on the real broker. `the relay role cannot bypass row-level security or read tenant tables` expects `rolbypassrls` false and SQLSTATE `42501` on `select * from memberships`.
- [ ] **Step 3:** Run both; expected: FAIL (no package, no connection).
- [ ] **Step 4:** Add the Redpanda service (`redpandadata/redpanda:v26.1.22`, `--mode dev-container`, `127.0.0.1:19092`, `auto_create_topics_enabled=true`, `default_topic_partitions=3`, a `rpk cluster health` healthcheck). Add `extensions: rdkafka` to setup-php. Require `mateusjunges/laravel-kafka:^3.0`.
- [ ] **Step 5:** Add `CREATE ROLE keystone_relay LOGIN PASSWORD 'keystone_relay' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE` and schema usage in both databases. `init.sql` runs only on a new volume, so run the same statements once on the existing container and put that command in the README.
- [ ] **Step 6:** Run the tests and `composer types:check`; expected: PASS. Commit `feat: add Kafka and a restricted relay role`.

### Task 2: Outbox

**Files:** Create the outbox migration, contracts and `Events/OutboxTenantEvents.php` in Tenancy. Modify the Tenant, Member, ApiClient and Workspace controllers, and `LockingOwnerSafeRemoval`. Test: `tests/Feature/Modules/Tenancy/OutboxTest.php`, `tests/Feature/Settings/ProfileUpdateTest.php`.

**Interfaces:**
- `TenantEvents::record(TenantEventType $type, string $subjectId, array $data, Principal $actor): void`. Throws `LogicException` when no tenant is active.
- `TenantEvent` is a readonly envelope with `toArray(): array` and `static fromArray(array $payload): self`.
- Table `outbox`: `id` bigint identity, `event_id` uuid unique, `tenant_id` uuid, `type`, `payload` jsonb, `created_at`, `published_at` nullable. Partial index on `id` where `published_at is null`.

`tenant_id` has **no** foreign key: a cascade would delete `tenant.deleted` before it is published. The id is allocated while the changed row is locked, so events about one record always have increasing ids.

- [ ] **Step 1: Write failing tests.**
  - `records an event for each write`: a dataset with every type in the catalogue, sent through the API, asserting type, subject, data, actor and tenant.
  - `records nothing when the request fails after writing`, `records nothing when an update changes nothing`.
  - `keeps tenant.deleted after the tenant is gone`.
  - `never stores a client secret`: the created secret does not appear in `payload`.
  - `the app role cannot change or delete events`: SQLSTATE `42501`.
  - `records member.removed in each tenant when an account is deleted`, and `records nothing when account deletion is refused`.
- [ ] **Step 2:** Run; expected: FAIL.
- [ ] **Step 3:** Migrate: `RowLevelSecurity::enable('outbox')`, revoke `UPDATE, DELETE` from `keystone_app`, grant `SELECT, DELETE, UPDATE (published_at)` to `keystone_relay`, and `CREATE POLICY relay ON outbox TO keystone_relay USING (true)`.
- [ ] **Step 4:** Record events in the controllers. In `LockingOwnerSafeRemoval`, check ownership in every tenant first and only then record, because a refusal commits its transaction.
- [ ] **Step 5:** `TenantIsolationTest::rowsOf` sorts by `id`; sort by the whole row instead, since later tables have no `id`. Run the full suite; expected: PASS. Commit `feat: save an event with every tenant write`.

### Task 3: Relay

**Files:** Create `Events/OutboxRelay.php`, `Console/RelayEvents.php`, `Console/PruneEvents.php`. Modify `routes/console.php`. Test: `tests/Feature/Modules/Tenancy/OutboxRelayTest.php`.

**Interfaces:** `OutboxRelay::publishBatch(int $limit = 100): ?int` returns the number published, or null when another relay holds the lock. Commands: `events:relay {--once}` and `events:prune`.

One batch is one transaction on `pgsql_relay`: `pg_try_advisory_xact_lock`, select the oldest unpublished rows by `id`, publish each with `publishSync`, set `published_at`. On a failure, mark the rows already delivered, commit, then rethrow. Selecting by `published_at is null` rather than by a stored position matters: ids can commit out of order, and a position would skip the late one.

- [ ] **Step 1: Write failing tests.** These need committed rows, so they leave the test transaction and clean up after themselves.
  - `publishes events in order with the tenant id as key`, `does not publish an event twice`.
  - `publishes an event whose transaction committed after a later id`.
  - `keeps the remaining events, in order, when the broker fails halfway`.
  - `does nothing while another relay holds the lock`.
  - `prunes published events after 7 days and never unpublished ones`.
- [ ] **Step 2:** Run; expected: FAIL. Implement. The loop waits 500 ms when idle, and backs off from 1 s to 30 s while the broker is down.
- [ ] **Step 3:** Schedule `events:prune` daily. Run; expected: PASS. Commit `feat: relay the outbox to Kafka`.

### Task 4: Consumers that apply each event once

**Files:** Create `Events/IdempotentEventRunner.php`, `Events/HandlerRegistry.php`, `Console/ConsumeEvents.php`, and the `processed_events` migration. Test: `tests/Feature/Modules/Tenancy/EventConsumerTest.php`.

**Interfaces:**
- `TenantEventHandler::handle(TenantEvent $event): void`. It runs inside the event's tenant context.
- `TenantEventHandlers::register(string $consumer, string $handlerClass): void`.
- `IdempotentEventRunner::run(string $consumer, TenantEvent $event): bool`, false when skipped.
- Table `processed_events`: primary key `(consumer, event_id)`, `tenant_id`, `processed_at`, with RLS. `keystone_relay` may select and delete, so `events:prune` can remove rows older than 30 days, well beyond Kafka's 7-day retention.
- Command `events:consume {consumer} {--stop-when-empty}`.

`run()` works in one tenant transaction: lock the tenant row with `FOR KEY SHARE` and skip if it is gone, `INSERT ... ON CONFLICT DO NOTHING`, skip if nothing was inserted, then call the handler.

- [ ] **Step 1: Write failing tests.**
  - `applies a repeated event once`, `applies one event once per consumer`.
  - `forgets the event when the handler fails, so a retry applies it`.
  - `skips events of a deleted tenant`, `runs the handler in the event's tenant only`.
  - `sends a message that keeps failing to the dead letter topic and continues`, and the same for a body that is not a valid envelope.
  - `stops without committing when the database is unreachable`: nothing reaches the dead letter topic, and a restart applies the event.
- [ ] **Step 2:** Run; expected: FAIL. Implement with `retryFailedMessages(3, [200, 1000, 5000])` and `withDlq()`. Turn lost database connections into the package's `ConsumerException`, which stops the consumer and leaves the offset uncommitted.
- [ ] **Step 3:** Run; expected: PASS. Commit `feat: consume events exactly once per consumer`.

### Task 5: Activity feed and usage

**Files:** Create the Notifications module with `RecordActivity`, `CountUsage`, their models, migration, resources, controllers and routes. Modify `Scopes.php`, `routes/api.php`, `bootstrap/providers.php`. Test: `tests/Feature/Modules/Notifications/{ActivityFeed,Usage}Test.php`.

**Interfaces:**
- `GET /tenants/{tenant}/activity` (`activity:read`): newest first, cursor pagination, 50 per page.
- `GET /tenants/{tenant}/usage` (`usage:read`): `members`, `workspaces`, `api_clients`.
- Both need `TenantAccess::canManage()`, because they reveal API clients. Plain members get 403.
- `activity_entries` has a unique `(tenant_id, event_id)`. `tenant_usage` has one row per tenant, updated with an atomic upsert.

- [ ] **Step 1: Write failing tests.** Each catalogue type gives one feed entry with its actor and data. Counts follow a sequence of adds and removals, and stay correct when every event is delivered twice. A tenant without events has zero counts, not a 404. Members get 403, and machine clients with the scope get 200.
- [ ] **Step 2:** Run; expected: FAIL. Implement, run again; expected: PASS, including `ArchitectureTest` and `TenantIsolationTest`. Commit `feat: add activity feed and usage read models`.

### Task 6: Notifications

**Files:** Create `NotifyMembers`, `Notification`, its policy, resource, controller and migration. Modify `TenantIsolationTest` (add a `notification` id). Test: `tests/Feature/Modules/Notifications/NotificationTest.php`.

**Interfaces:**
- `GET /tenants/{tenant}/notifications` (`notifications:read`): the caller's own, newest first, cursor pagination.
- `PATCH /tenants/{tenant}/notifications/{notification}` (`notifications:write`) with `{"read": true|false}`.
- Machine clients get 403: they have no inbox.

- [ ] **Step 1: Write failing tests.**
  - `notifies a user who was added` and `whose role changed`, but not when they did it themselves.
  - `returns 404 for another member's notification in the same tenant`.
  - `removes a user's notifications when they leave the tenant`.
  - `skips a user whose account no longer exists`.
- [ ] **Step 2:** Run; expected: FAIL. Implement, run again; expected: PASS. Commit `feat: notify members about their own access`.

### Task 7: End-to-end proof and README

**Files:** Create `tests/Feature/EventPipelineTest.php`. Modify `README.md` and the local `CLAUDE.md`.

- [ ] **Step 1:** Test `loses and repeats nothing when the relay and a consumer crash`: make 20 API writes in two tenants, stop the relay after publishing but before it marks its batch, stop the consumer after its database commit but before its offset commit, then restart both. Expected: exactly one feed entry per event, exact usage counts, and no entry in the wrong tenant.
- [ ] **Step 2:** Mutation check: remove the `processed_events` insert and see this test fail, then restore it.
- [ ] **Step 3:** README: an event-flow section, the worker commands, installing `rdkafka` on Windows, macOS and Linux, the one-time role command, and milestone 2 ticked.
- [ ] **Step 4:** Run `composer ci:check`; expected: exit 0. Commit `test: prove events survive crashes`.

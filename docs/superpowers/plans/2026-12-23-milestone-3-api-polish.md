# Keystone Milestone 3: API Polish Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An API with one documented format for data and errors, a limit per tenant and plan, metered requests, and an audit log in which edits are detectable.

**Architecture:** One exception renderer turns every API error into JSON:API. A hand-written OpenAPI file describes the API, and every feature test checks its responses against it. Redis holds the rate limit windows and the request counters; a scheduled command copies the counters to PostgreSQL. The audit log is a fourth Kafka consumer that chains each entry to the previous one with a keyed hash.

**Tech Stack:** Laravel 13 JSON:API resources, OpenAPI 3.0.3, `league/openapi-psr7-validator` (dev only), Redis 8 through phpredis, PostgreSQL 17, Pest 5.

**Spec:** the Keystone build plan (kept outside this repository), milestone 3 ("JSON:API, OpenAPI spec, rate limits, usage metering, audit log").

## Decisions to review

1. **Error bodies change.** `{"message", "errors"}` becomes JSON:API `{"errors": [...]}` on every `/api/v1` route. `/oauth/*` keeps the OAuth2 format. Request bodies stay plain JSON, because the spec asks for JSON:API responses only.
2. **Lists become pages.** Members, API clients and workspaces return 50 items at a time, oldest first, instead of everything. The parameters are `page[cursor]` and `page[size]` (1 to 100). Activity and notifications change from `cursor` to the same names.
3. **The OpenAPI file is written by hand** and checked by the tests, instead of generated. Generated specs repeat the code's mistakes. The new dev dependency installs 8 packages.
4. **Three plans:** `free` 60, `pro` 600 and `enterprise` 6,000 requests per minute, shared by the whole tenant. There is no billing, so an operator changes a plan with `php artisan tenants:plan`. The API can show the plan but not change it.
5. **If Redis is down, the API keeps working** without limits or metering, and logs an error. The alternative is that a Redis outage takes the API down.
6. **RateLimit headers follow draft 12** of the IETF document (November 2026). It is not a final standard: this draft renamed the parameters to `a` and `w`, and a later one could change them again.
7. **Metering counts accepted requests per tenant and UTC day.** Totals reach PostgreSQL once a minute. If Redis loses its data, that day is undercounted.
8. **The audit log outlives its tenant.** Deleting a tenant leaves its audit entries, readable only by an operator. They hold names and user ids, but no emails.
9. **The audit hash uses a secret key (HMAC).** With a plain hash, anyone who can edit the table could also recompute the chain. The key is `AUDIT_KEY` in the environment, and changing it makes older entries fail verification.
10. **Dead letters can be replayed.** This was deferred from milestone 2. It is included because an audit log with a permanent gap is not complete.

## Global Constraints

- "API responses follow JSON:API using Laravel 13's built-in resources, with an OpenAPI spec kept next to the code."
- "Per-tenant rate limits by plan tier in Redis, returned in standard RateLimit headers."
- "An audit log where each row includes a hash of the previous one, so edits are detectable."
- "Integration tests run against real Postgres, Redis and Kafka in Docker."
- Content type of every API body: `application/vnd.api+json`.
- All earlier rules still apply: tenant tables use `RowLevelSecurity::enable`, state lives in `scoped` bindings, migrations run as `pgsql_owner`, every tenant write records an event, modules use each other only through `Contracts`, Pint runs before each commit.

## Review Focus

1. **Redis is down or slow.** Expected: requests succeed within 2 seconds, without RateLimit headers, and an error is logged. (Task 4)
2. **Someone outside the tenant sends many requests to it.** Expected: 404s that use none of the tenant's quota. (Task 4)
3. **Two audit consumers handle events of one tenant at the same time, or one event arrives twice.** Expected: one unbroken chain, with each event once. (Task 6)
4. **A tenant is deleted while its events are still in Kafka.** Expected: `tenant.deleted` and everything before it are in the audit log, and the chain verifies. (Task 6)
5. **An unexpected exception, or an unknown record id.** Expected: a 500 or 404 without class names, SQL or stack traces, even with debug mode on. (Task 1)

## File Structure

```
openapi.yaml                                             the API contract
app/Http/JsonApi/ErrorResponse.php                       exception -> JSON:API errors
app/Http/Middleware/LimitRequests.php                    abstract: Redis window, headers, 429
app/Http/Middleware/LimitPrincipal.php                   60 a minute on routes without a tenant
app/Modules/Tenancy/
  Contracts/{PageFromRequest,TenantPlan,ApiUsage}.php
  Http/Middleware/LimitTenant.php                        quota from the tenant's plan, then meters
  Metering/{RedisRequestMeter,StoredApiUsage}.php
  Console/{ChangeTenantPlan,FlushApiUsage,ReplayDeadLetters}.php
app/Modules/Notifications/
  Audit/{AuditChain,AuditHash}.php
  Consumers/RecordAudit.php, Console/VerifyAudit.php
  Models/AuditEntry.php, Policies/AuditEntryPolicy.php
  Http/Controllers/AuditController.php, Http/Resources/AuditEntryResource.php
tests/OpenApiContract.php                                validates a TestResponse against openapi.yaml
```

---

### Task 1: JSON:API errors

**Files:**
- Create: `app/Http/JsonApi/ErrorResponse.php`
- Modify: `bootstrap/app.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/JsonApiErrorTest.php`; update tests that read `message` or `errors.<field>`

**Interfaces:**
- Produces: `ErrorResponse::from(Throwable $e, Request $request): JsonResponse`. Each error is `{status: "422", title, detail?, source?}`.

- [ ] **Step 1: Write the failing tests.** Dataset of status and title, each asserting content type `application/vnd.api+json`, `errors.0.status` and `errors.0.title`:
  - no token → 401 `Unauthorized`; missing scope → 403 `Forbidden`; unknown tenant → 404 `Not Found`; wrong method → 405 `Method Not Allowed`; `UniqueConstraintViolationException` → 409 `Conflict`; invalid UTF-8 → 400 `Bad Request`.
  - `it('returns one error per validation failure')`: `POST api-clients` with `{"scopes": ["nope"]}` → 422, with `source.pointer` values `/name` and `/scopes/0`, and the Laravel message in `detail`.
  - `it('never reveals internals')`: with `app.debug` true, a route throwing `RuntimeException('secret SQL')` → 500 whose body contains neither `secret` nor `RuntimeException`; an unknown workspace id → 404 whose body does not contain `App\\`.
  - `it('leaves the OAuth endpoints alone')`: a wrong secret at `/oauth/token` → `error` is `invalid_client`.
  - `it('still rolls back a failed request')`: a tenant route that writes and then throws leaves no row.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/JsonApiErrorTest.php`. Expected: FAIL on content type.
- [ ] **Step 3: Implement.** Register one `$exceptions->render()` for `api/*` that runs after Laravel has mapped exceptions to HTTP ones, and replace the existing 409 renderer. `title` is the standard status text. `detail` appears only for validation errors, 409 and the app's own `abort()` messages below 500. Keep headers such as `Retry-After`. Call `JsonApiResource::configure(version: '1.1')` in `AppServiceProvider`.
- [ ] **Step 4: Update the older assertions**, then run the full suite. Expected: PASS.
- [ ] **Step 5: Commit** `feat: return errors in JSON:API format`

### Task 2: One way to page through lists

**Files:**
- Create: `app/Modules/Tenancy/Contracts/PageFromRequest.php`
- Delete: `app/Modules/Notifications/Http/CursorFromRequest.php`
- Modify: the five list controllers (`Member`, `ApiClient`, `Workspace`, `Activity`, `Notification`)
- Test: `tests/Feature/PaginationTest.php`; update the cursor tests of activity and notifications

**Interfaces:**
- Produces: `PageFromRequest::paginate(Request $request, Builder $query, string $direction = 'asc'): CursorPaginator`. It orders by `id` (UUIDv7, so by creation time).

- [ ] **Step 1: Write the failing tests**, with a dataset over all five lists:
  - 3 records and `page[size]=2` → 2 items and a `links.next`; following it → the third item and `links.next` null; no item appears twice.
  - `page[size]` of `0`, `101`, `x` → 400 with `source.parameter` `page[size]`.
  - `page[cursor]` of `x`, an array, and a cursor whose id is not a UUID → 400 with `source.parameter` `page[cursor]`.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Default size 50. `links.next` must keep `page[size]`. `GET /tenants` stays unpaged: it lists only the caller's own tenants.
- [ ] **Step 4: Run** the new test plus the module tests. Expected: PASS.
- [ ] **Step 5: Commit** `feat: page every tenant list the same way`

### Task 3: The OpenAPI contract

**Files:**
- Create: `openapi.yaml`, `tests/OpenApiContract.php`, `tests/Feature/OpenApiTest.php`
- Modify: `composer.json` (`league/openapi-psr7-validator` ^0.24, dev), `routes/api.php`, `tests/Pest.php`

**Interfaces:**
- Produces: `OpenApiContract::assertDescribes(TestResponse $response): void`, called by the `api()` helper for every response, so every existing feature test is also a contract test. Public route `GET /api/v1/openapi.yaml`, named `api.openapi`.

- [ ] **Step 1: Write the failing tests:**
  - `it('describes exactly the routes that exist')`: the set of `METHOD /path` from `Route::getRoutes()` with the `api.` name prefix equals the set in the file, in both directions.
  - `it('names the scope of every operation')`: the scopes in each operation's `security` equal those in the route's `CheckToken` middleware.
  - `it('serves the document')`: 200 without a token.
  - `it('notices an undocumented field')`: `assertDescribes` throws for a workspace response with an extra attribute.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Write `openapi.yaml`.** Security schemes: OAuth2 authorization code and client credentials, with every scope from `Scopes`. Object schemas set `additionalProperties: false`. Shared components for errors, pagination parameters and links. Every operation lists its real error statuses.
- [ ] **Step 4: Implement `OpenApiContract`** with the PSR-7 bridge already installed through Passport. Load the file once per process. Validate the request as well when the response is 2xx.
- [ ] **Step 5: Run the full suite.** Expected: PASS. A mismatch is a finding: correct whichever of the file and the code is wrong.
- [ ] **Step 6: Commit** `feat: describe the API with OpenAPI and check it in every test`

### Task 4: Plans and rate limits

**Files:**
- Create: `LimitRequests`, `LimitPrincipal`, `LimitTenant`, `TenantPlan`, `ChangeTenantPlan`, migration `add_plan_to_tenants_table`
- Modify: `compose.yaml`, `.env.example`, `config/database.php`, `.github/workflows/tests.yml` (`extensions: rdkafka, redis`), `phpunit.xml`, `bootstrap/app.php`, module `routes.php` files, `PrincipalType`, `TenantEventType`, `TenantResource`, `openapi.yaml`
- Test: `tests/Feature/RateLimitTest.php`, `tests/Feature/Modules/Tenancy/TenantPlanTest.php`

**Interfaces:**
- Produces:
  - `enum TenantPlan: string { Free = 'free'; Pro = 'pro'; Enterprise = 'enterprise'; requestsPerMinute(): int }`
  - `abstract LimitRequests::limit(Request $request): array{policy: string, key: string, quota: int}` and an overridable `accepted(Request $request): void`, called only after Redis accepted the request
  - `PrincipalType::System = 'system'`, event `tenant.plan_changed` with data `plan`, `previous_plan`
  - `tenants:plan {tenant} {plan}`

- [ ] **Step 1: Add Redis.** Image `redis:8.12.2-alpine`, `--appendonly yes`, port `127.0.0.1:6379`, a volume and a `redis-cli ping` health check. Connection timeout 0.5 s, one attempt. Tests use a random key prefix per process.
- [ ] **Step 2: Write the failing tests:**
  - A free tenant's first response has `RateLimit-Policy: "free";q=60;w=60` and `RateLimit: "free";a=59;w=<1 to 60>`.
  - Request 61 → 429 with `Retry-After` equal to the `w` of `RateLimit`, a JSON:API error, and `a=0`.
  - Two members and a machine client share one quota; another tenant's quota is untouched.
  - 404s and 422s from a member carry the headers and count. 61 requests from an outsider leave the tenant at `a=59` on its next request.
  - Routes without a tenant: `"principal";q=60;w=60` for each principal.
  - Redis unreachable (closed port) → 200 without the headers in under 2 seconds, one logged error.
  - `tenants:plan` changes the quota on the next request and records `tenant.plan_changed` by `system`; the same plan again records nothing; an unknown plan or tenant fails with exit code 1.
  - `POST /tenants` with `"plan": "enterprise"` still creates a free tenant.
- [ ] **Step 3: Run them.** Expected: FAIL.
- [ ] **Step 4: Implement** on Laravel's `DurationLimiter`, which counts atomically in Redis. `LimitTenant` runs after `tenant` and before route binding. The `plan` column has a CHECK constraint and default `free`, and is not fillable.
- [ ] **Step 5: Run** both files, `OpenApiTest` and `TenantIsolationTest`. Expected: PASS.
- [ ] **Step 6: Commit** `feat: limit requests per tenant and plan`

### Task 5: Request metering

**Files:**
- Create: `RedisRequestMeter`, `StoredApiUsage`, `ApiUsage`, `FlushApiUsage`, migration `create_api_usage_table` (`tenant_id`, `day`, `requests`; primary key `(tenant_id, day)`)
- Modify: `LimitTenant`, `UsageController`, `TenantUsageResource`, `routes/console.php`, `openapi.yaml`
- Test: `tests/Feature/Modules/Tenancy/ApiUsageTest.php`

**Interfaces:**
- Consumes: `LimitRequests::accepted()`
- Produces: `ApiUsage::today(): int`, `ApiUsage::thisMonth(): int` for the active tenant; `usage:flush`, scheduled every minute; `api_requests: {today, this_month}` in `GET /usage`

- [ ] **Step 1: Write the failing tests:**
  - 3 accepted requests, then `usage:flush` → `today` is 3. Flushing twice changes nothing.
  - A 429 is not counted.
  - A flush after a crash that saved only some tenants completes the rest without double counting.
  - Requests at 23:59 and 00:01 UTC land on two days; both flush after midnight; on the 1st, `this_month` excludes the day before.
  - A counter lower than the stored value (Redis lost data) does not reduce it.
  - A tenant deleted before the flush is skipped, and the others are saved.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** One Redis hash per UTC day, field = tenant id, expiring after 3 days. The flush writes the day's total, not a difference: `requests = GREATEST(api_usage.requests, excluded.requests)`, for today and yesterday. That is why it can be repeated safely.
- [ ] **Step 4: Run** the file and the Notifications tests. Expected: PASS.
- [ ] **Step 5: Commit** `feat: meter API requests per tenant`

### Task 6: Audit log

**Files:**
- Create: the `Audit`, consumer, console, model, policy, controller and resource files listed above; migration `create_audit_entries_table`; `app/Modules/Tenancy/Contracts/OutlivesTenant.php`
- Modify: `IdempotentEventRunner`, `NotificationsServiceProvider`, `Scopes`, `MachineScopes`, `config/app.php` (`audit_key`), `.env.example`, `routes/console.php`, `openapi.yaml`
- Test: `tests/Feature/Modules/Notifications/AuditLogTest.php`, additions to `EventPipelineTest`

**Interfaces:**
- Produces:
  - Marker interface `OutlivesTenant` for handlers that also run for deleted tenants. The runner then skips the tenant check and `processed_events`, whose foreign key needs the tenant, so the handler must recognise repeats itself.
  - `AuditChain::append(TenantEvent $event): void`, `AuditChain::verify(string $tenantId): ?int` (the first broken sequence number, or null)
  - `AuditHash::of(string $previousHash, int $sequence, TenantEvent $event): string`
  - Consumer `audit`; scope `audit:read` for users and machines; `GET /tenants/{tenant}/audit-log`, newest first, owners and admins only; `audit:verify {tenant?}`, scheduled daily

**Table `audit_entries`:** `id`, `tenant_id` (no foreign key), `sequence`, `event_id`, `event`, `actor_type`, `actor_id`, `subject_id`, `data`, `occurred_at`, `previous_hash`, `hash`. Unique: `(tenant_id, sequence)` and `(tenant_id, event_id)`. Row-level security, with `UPDATE` and `DELETE` revoked from `keystone_app`. `keystone_relay` may read only the `tenant_id` column, so that `audit:verify` can list tenants, deleted ones included.

**Hash:** HMAC-SHA256 with `AUDIT_KEY` over the JSON array `[previous_hash, sequence, event_id, event, actor_type, actor_id, subject_id, data, occurred_at]`. `data` has its keys sorted at every level, because PostgreSQL's `jsonb` does not keep their order, and `occurred_at` uses the envelope's UTC microsecond format. The first entry's previous hash is 64 zeros.

- [ ] **Step 1: Write the failing tests:**
  - Three events → sequences 1 to 3, each `previous_hash` equal to the hash before it, and `verify` returns null after reading back from the database. Include nested data with unsorted keys and non-ASCII text.
  - As the table owner: change `data` of entry 2 → `verify` returns 2; delete entry 2 → 3; swap two entries → the first of them; recompute entry 2's hash with a different key → 2.
  - The app role gets a permission error for `UPDATE`, `DELETE` and `TRUNCATE`.
  - The same event twice → one entry. Two processes appending to one tenant at once → an unbroken chain.
  - `tenant.deleted`, delivered after the tenant is gone, is appended, and `audit:verify` covers that tenant.
  - `audit:verify` exits 1 and logs a critical error that names the tenant and sequence when a chain is broken. An empty `AUDIT_KEY` throws.
  - Endpoint: owner and admin 200, member 403, machine with the scope 200. Hashes are in the response.
  - `EventPipelineTest`: the audit consumer also crashes partway, and its chain is complete.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Take `pg_advisory_xact_lock` for the tenant before reading the last entry. It is the only lock in that transaction, so it cannot deadlock.
- [ ] **Step 4: Run** the file, `EventPipelineTest`, `EventConsumerTest`, `TenantIsolationTest` and `OpenApiTest`. Expected: PASS.
- [ ] **Step 5: Mutation check:** leave `previous_hash` out of the hash. Expected: the tampering tests fail. Restore it.
- [ ] **Step 6: Commit** `feat: keep a tamper-evident audit log`

The chain cannot show that its newest entries were cut off. `audit:verify` therefore prints each chain's length and last hash, which an operator can store elsewhere. The README says so.

### Task 7: Replay dead letters, and document the milestone

**Files:**
- Create: `ReplayDeadLetters`
- Modify: `README.md`, local `CLAUDE.md`
- Test: `tests/Feature/Modules/Tenancy/ReplayDeadLettersTest.php`

**Interfaces:**
- Produces: `events:replay-dead-letters`, which republishes to the main topic with the original key and body

- [ ] **Step 1: Write the failing tests:** an event that failed for one consumer is applied after the replay, and the consumers that already had it skip it; a second replay republishes nothing; an event that fails again returns to the dead letter topic and the command still ends; a crash before the offset commit repeats messages but loses none.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Note each partition's end offset at the start and stop there, or a message that fails again would loop forever. Commit offsets only after the producer has flushed.
- [ ] **Step 4: README:** errors and paging, plans and headers, metering, the audit log with its limit, the new commands and the `audit` worker, Redis, the upgrade steps (`AUDIT_KEY`, Redis settings, migrate), and a tick for milestone 3.
- [ ] **Step 5: Check by hand:** stop Redis while the server runs and see requests succeed; start it again and see the headers return.
- [ ] **Step 6: Run** the full suite and `composer ci:check`. Expected: exit 0.
- [ ] **Step 7: Commit** `feat: replay dead letters, and document milestone 3`

## Not in this milestone

- Billing, and changing a plan through the API.
- A limit on repeated 404s from outsiders. The load balancer's rules cover that in milestone 6.
- An HTML page for the API documentation. `openapi.yaml` opens in any OpenAPI viewer.
- The rare deadlocks and the statement timeout case deferred from milestone 2.

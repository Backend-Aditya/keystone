# Keystone Milestone 1: Tenancy Foundation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn the starter kit into a multi-tenant API where PostgreSQL itself stops one tenant from seeing another's data, authenticated with Passport user and machine tokens.

**Architecture:** Modules live in `app/Modules/{Identity,Tenancy,Workspaces}` and talk only through each other's `Contracts` namespace. Dependencies run one way: Workspaces → Tenancy → Identity. Every tenant request runs in one database transaction that carries the tenant id as a transaction-local setting, which row-level security (RLS) policies read.

**Tech Stack:** PHP 8.5, Laravel 13, PostgreSQL 17, PgBouncer (transaction pooling), Laravel Passport 13, Pest 5, Inertia/React for the OAuth consent page only.

**Spec:** the Keystone build plan (kept outside this repository), milestone 1 ("modules, tenancy, row-level security, Passport").

**Later milestones** (outbox/Kafka, API polish, Octane, observability, Terraform, README/demo) each get their own plan once the previous one is finished.

## Decisions to review

1. **Notifications module is deferred to milestone 2.** Its first real work is consuming events, which do not exist yet. The architecture test discovers modules from disk, so it covers Notifications when it arrives.
2. **`User` stays in `App\Models`** as shared code. Fortify, the settings pages and existing tests all depend on it.
3. **The tenant is in the URL:** `/api/v1/tenants/{tenant}/...`, for users and machines alike. No access returns 404, never 403, so tenant ids cannot be probed.
4. **Members are added by the email of an existing user.** Email invitations are out of scope.
5. **SQLite is dropped**, in tests too, because it has no RLS. Docker must be running for local development.
6. **New top-level items:** `docker/`, `compose.yaml`, `README.md`. New dependency: `laravel/passport`.
7. **`git init`** is run, with a baseline commit on `main` and work on branch `milestone-1-tenancy`. Nothing is pushed.

## Global Constraints

- "Row-level security on every tenant table, with FORCE enabled so even the table owner can't skip it. The app connects as a role that can't bypass it."
- "The tenant id is set per transaction (SET LOCAL), which is safe with PgBouncer. If it's missing, queries return nothing."
- "Each module owns its tables, and Pest architecture tests stop one module from reaching into another's code."
- Tenant tables have a non-null `tenant_id uuid`. Foreign keys between tenant tables must be composite and include `tenant_id`, because PostgreSQL foreign key checks bypass RLS.
- Tenant and tenant-owned ids are UUIDs, and routes constrain them with `whereUuid`.
- Never keep tenant state in statics or plain singletons (Octane comes in milestone 4). Use `scoped` bindings.
- API resources extend `Illuminate\Http\Resources\JsonApi\JsonApiResource`.
- `artisan make:` generates files where a generator exists. Run `vendor/bin/pint --dirty --format agent` before each commit.
- Factories for module models live in `Database\Factories\Modules\<Module>\Models` and set `$model` explicitly.
- Commit messages end with `Co-Authored-By: Claude Opus 5.6 <noreply@anthropic.com>`.

## Review Focus

1. **A request writes, then throws.** Laravel's router turns exceptions into responses inside the middleware stack, so a naive `DB::transaction` would commit the partial write. Expected: rolled back. (Task 5)
2. **A user token whose user was deleted.** Passport still resolves its client, so it could pass as a machine. Expected: 401. (Task 3)
3. **A sole owner deletes their account.** The cascade would leave an ownerless tenant. Expected: refused with a clear message. (Task 6)
4. **A machine client asks for more scopes than it was granted,** such as `clients:write`. Expected: it never gets them. (Tasks 3 and 7)
5. **A user belongs to two tenants and lists members of one.** The "my memberships" policy must not add rows from the other. Expected: only the current tenant's rows. (Tasks 2 and 5)

## File Structure

```
compose.yaml                         Postgres 17 and PgBouncer
docker/postgres/init.sql             roles, databases, default grants
routes/api.php                       loads each module's routes under /api/v1
app/Modules/Identity/
  Contracts/                         Principal, PrincipalType, MachineClients, MachineCredentials, MachineScopes
  Http/Middleware/AuthenticatePrincipal.php
  Http/Controllers/CurrentTokenController.php
  Services/PassportMachineClients.php
  Scopes.php, IdentityServiceProvider.php, routes.php
app/Modules/Tenancy/
  Contracts/                         TenantContext, TenantAccess, TenantRole, BelongsToTenant,
                                     RowLevelSecurity, SoleOwnerCheck
  Database/Migrations/, Models/      Tenant, Membership, ApiClient
  Http/, Policies/, Services/, TenancyServiceProvider.php, routes.php
app/Modules/Workspaces/              same shape; model Workspace
resources/js/pages/oauth/authorize.tsx
tests/Feature/Modules/<Module>/      one test file per behavior
tests/Feature/ArchitectureTest.php
tests/RefreshTenantDatabase.php
```

---

### Task 1: Repository baseline on PostgreSQL

**Files:**
- Create: `compose.yaml`, `docker/postgres/init.sql`, `tests/RefreshTenantDatabase.php`, `tests/Feature/DatabaseRoleTest.php`
- Modify: `config/database.php`, `.env.example`, `.env` (DB lines only), `phpunit.xml`, `tests/Pest.php`, `composer.json`, `vite.config.ts`, `.github/workflows/tests.yml`

**Interfaces:**
- Produces: connection `pgsql` (role `keystone_app`, through PgBouncer) and `pgsql_owner` (role `keystone_owner`, direct). Migrations always run with `--database=pgsql_owner`. Trait `Tests\RefreshTenantDatabase`.

- [ ] **Step 1: Baseline commit.** `git init -b main`, check that `git status --short` lists neither `.env` nor `database.sqlite`, commit as `chore: Laravel React starter kit baseline`, then `git switch -c milestone-1-tenancy`.
- [ ] **Step 2: Fix the failing format check.** Add `keystone-build-plan.md` and `docs/**` to `fmt.ignorePatterns` in `vite.config.ts`. Run `npm run check`; expected: exit 0.
- [ ] **Step 3: Write `docker/postgres/init.sql`.** Local-only passwords equal the role names.
  - `keystone_owner`: `LOGIN NOSUPERUSER NOBYPASSRLS`. `keystone_app`: the same attributes, and it owns nothing.
  - Databases `keystone` and `keystone_test`, owned by `keystone_owner`.
  - In each database: `public` schema owned by `keystone_owner`, `USAGE` granted to `keystone_app`, and default privileges for tables created by `keystone_owner` giving `keystone_app` `SELECT, INSERT, UPDATE, DELETE` on tables and `USAGE, SELECT` on sequences.
- [ ] **Step 4: Write `compose.yaml`.**
  - `postgres`: `postgres:17-alpine`, `127.0.0.1:5432`, named volume, init script mounted, `pg_isready` healthcheck.
  - `pgbouncer`: `edoburu/pgbouncer:v1.26.2-p0`, `127.0.0.1:6432`, `LISTEN_PORT=6432`, `POOL_MODE=transaction`, `AUTH_TYPE=scram-sha-256`, user `keystone_app`, no fixed database name so both databases work, TCP healthcheck, starts after Postgres is healthy.
  - Run `docker compose up -d --wait`; expected: both healthy.
- [ ] **Step 5: Configure the connections.** `pgsql` defaults: port `6432`, database `keystone`, username `keystone_app`, and `'options' => [\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true]`, because named prepared statements do not survive transaction pooling. `pgsql_owner` uses `DB_OWNER_HOST`, `DB_OWNER_PORT` (5432), `DB_OWNER_USERNAME`, `DB_OWNER_PASSWORD` and the same `DB_DATABASE`. Set the default connection to `pgsql`. Mirror this in both env files.
- [ ] **Step 6: Write the failing test** in `DatabaseRoleTest.php`:

```php
it('connects as a role that cannot bypass row-level security', function () {
    $role = DB::selectOne('select rolname, rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolname)->toBe('keystone_app')
        ->and($role->rolsuper)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse();
});

it('does not own any table', function () {
    expect(DB::table('pg_tables')->where('tableowner', 'keystone_app')->count())->toBe(0);
});
```

  Run `php artisan test --compact tests/Feature/DatabaseRoleTest.php`; expected: FAIL, because tests still use SQLite.
- [ ] **Step 7: Move the suite to PostgreSQL.** In `phpunit.xml`, set `DB_CONNECTION=pgsql` and `DB_DATABASE=keystone_test`. `RefreshTenantDatabase` uses `RefreshDatabase` and overrides `migrateFreshUsing(): array` to add `'--database' => 'pgsql_owner'`. The override must be in a trait: Pest applies the trait to the generated test class, so a method on `Tests\TestCase` would lose. Use the new trait in `tests/Pest.php`.
- [ ] **Step 8: Run everything.** `php artisan migrate --database=pgsql_owner`, then `php artisan test --compact`. Expected: all 42 existing tests and the 2 new ones pass.
- [ ] **Step 9: Update scripts and CI.** In `composer.json`, both migrate commands get `--database=pgsql_owner`, `types:check` becomes `phpstan analyse --memory-limit=1G`, and the SQLite `touch` line goes. In the workflow, add `docker compose up -d --wait` before `composer setup`. Run `composer ci:check`; expected: exit 0.
- [ ] **Step 10: Commit** `feat: run on PostgreSQL through PgBouncer with a restricted role`.

### Task 2: Tenant context and row-level security

**Files:**
- Create: Identity `Contracts/{Principal,PrincipalType}.php`; Tenancy `Contracts/{TenantContext,TenantRole,BelongsToTenant,RowLevelSecurity}.php`, `Services/PostgresTenantContext.php`, `Models/{Tenant,Membership,ApiClient}.php`, `TenancyServiceProvider.php`, one migration for the three tables; three factories
- Modify: `bootstrap/providers.php`
- Test: `tests/Feature/ArchitectureTest.php`, `tests/Feature/Modules/Tenancy/{TenantContextTest,RowLevelSecurityTest}.php`

**Interfaces:**
- Produces:

```php
enum PrincipalType: string { case User = 'user'; case Client = 'client'; }

final readonly class Principal
{
    public function __construct(public PrincipalType $type, public string $id) {}
}

enum TenantRole: string { case Owner = 'owner'; case Admin = 'admin'; case Member = 'member'; }

interface TenantContext
{
    /** Run the callback in a transaction limited to one tenant. */
    public function run(string $tenantId, Closure $callback): mixed;

    /** Run the callback in a transaction that can read only the principal's own memberships, API clients and tenants. */
    public function asPrincipal(Principal $principal, Closure $callback): mixed;

    public function id(): ?string;

    /** @throws LogicException when no tenant is active */
    public function requireId(): string;
}

final class RowLevelSecurity
{
    public static function enable(string $table, string $tenantColumn = 'tenant_id'): void;
}
```

  - `BelongsToTenant` is a model trait that fills `tenant_id` from `requireId()` on `creating`.
- Tables:
  - `tenants`: `id uuid`, `name`, timestamps. No slug: a global unique value would reveal other tenants.
  - `memberships`: `id uuid`, `tenant_id`, `user_id` (both cascade on delete), `role`, timestamps, unique `(tenant_id, user_id)`, index on `user_id`.
  - `api_clients`: `id uuid`, `tenant_id` (cascade), `oauth_client_id uuid unique`, `name`, `revoked_at` nullable, timestamps.

- [ ] **Step 1: Write the failing tests.** Seed two tenants, A and B, each inside its own `run()`.

```php
// ArchitectureTest.php: module names come from the directories in app/Modules
foreach ($modules as $module) {
    foreach (array_diff($modules, [$module]) as $other) {
        arch("{$module} uses {$other} only through its contracts")
            ->expect("App\\Modules\\{$module}")
            ->not->toUse("App\\Modules\\{$other}")
            ->ignoring("App\\Modules\\{$other}\\Contracts");
    }
}

// RowLevelSecurityTest.php
it('forces row-level security on every table with a tenant_id column', function () {
    $unprotected = DB::select(<<<'SQL'
        select c.relname from pg_class c
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        join pg_attribute a on a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped
        where c.relkind in ('r', 'p') and not (c.relrowsecurity and c.relforcerowsecurity
            and exists (select 1 from pg_policy p where p.polrelid = c.oid))
        SQL);

    expect($unprotected)->toBe([]);
});
```

  Remaining tests, by name and required assertion:
  - `RowLevelSecurityTest`
    - `returns no rows when no tenant is set`: counts of `tenants`, `memberships` and `api_clients` are 0.
    - `reads only the current tenant's rows`: inside A, `Tenant::pluck('id')` is `[A]`.
    - `cannot update or delete another tenant's rows`: inside A, both statements against B affect 0 rows, and B is unchanged when read inside B.
    - `cannot insert a row for another tenant`: inside A, a raw insert with B's id throws `QueryException` with SQLSTATE `42501`.
  - `TenantContextTest`
    - `clears the tenant when the callback finishes`: `id()` is null and `Tenant::count()` is 0.
    - `clears the tenant and rolls back when the callback throws`.
    - `refuses to switch tenant inside a tenant`: nested `run(B)` in A throws `LogicException`; nested `run(A)` works.
    - `lists only the principal's own tenants`: a user in A and B sees both through `asPrincipal`, but not C.
    - `cannot write through a principal context`: updating a tenant affects 0 rows.
    - `shows only the current tenant's memberships to a user in two tenants`: inside `run(A)`, `Membership::pluck('tenant_id')->unique()` is `[A]`.
- [ ] **Step 2: Run them.** Expected: FAIL, classes not found.
- [ ] **Step 3: Write the migration and `RowLevelSecurity`.** `enable()` runs `ENABLE` and `FORCE ROW LEVEL SECURITY` and adds policy `tenant_isolation` for all commands. `USING` and `WITH CHECK` are both `<column> = NULLIF(current_setting('app.tenant_id', true), '')::uuid`. `NULLIF` matters: after the first `SET LOCAL` on a pooled connection, the setting reads as an empty string instead of null. For `tenants`, the column is `id`.
- [ ] **Step 4: Add the `principal_read` policies**, `FOR SELECT` only: `memberships` where `user_id` equals `app.user_id`; `api_clients` where `oauth_client_id` equals `app.client_id` and `revoked_at` is null; `tenants` where `id` is in either set.
- [ ] **Step 5: Implement `PostgresTenantContext`**, bound with `scoped`. The restore step is not obvious, so follow this shape:

```php
return DB::transaction(function () use ($settings, $callback) {
    $this->apply($settings);          // select set_config(name, value, true) for all three settings
    $result = $callback();
    $this->apply($this->emptySettings()); // on success only: after a failure the transaction may be
                                          // aborted, and the rollback restores the settings anyway
    return $result;
});
```

  The in-memory id is reset in a `finally` around this. `run()` always sets the user and client settings to `''`. A nested `run()` for the same tenant just calls the callback. Every other nesting of `run()` and `asPrincipal()` throws `LogicException`.
- [ ] **Step 6: Run the tests, then `composer types:check`.** Expected: PASS.
- [ ] **Step 7: Commit** `feat: isolate tenants with forced row-level security`.

### Task 3: Passport tokens and principals

**Files:**
- Create: Identity `Contracts/{MachineClients,MachineCredentials,MachineScopes}.php`, `Scopes.php`, `Services/PassportMachineClients.php`, `Http/Middleware/AuthenticatePrincipal.php`, `Http/Controllers/CurrentTokenController.php`, `IdentityServiceProvider.php`, `routes.php`; `routes/api.php`; published Passport migrations plus one adding nullable text `scopes` to `oauth_clients`
- Modify: `app/Models/User.php`, `config/auth.php`, `bootstrap/app.php`, `composer.json`
- Test: `tests/Feature/Modules/Identity/{MachineTokenTest,UserTokenTest}.php`

**Interfaces:**
- Consumes: `Principal`, `PrincipalType`.
- Produces:

```php
final readonly class MachineCredentials
{
    public function __construct(public string $clientId, public string $secret) {}
}

interface MachineClients
{
    /** @param list<string> $scopes */
    public function create(string $name, array $scopes): MachineCredentials;

    /** Revokes the client and all its tokens. */
    public function revoke(string $clientId): void;
}
```

  - Route middleware alias `principal`. It puts a `Principal` in request attribute `principal` and the Passport `AccessToken` in `access_token`.
  - `Scopes::ALL` (scope => description) with `tenants:read`, `tenants:write`, `members:read`, `members:write`, `clients:read`, `clients:write`, `workspaces:read`, `workspaces:write`.
  - `Contracts\MachineScopes::ALL` (`list<string>`): `tenants:read`, `members:read`, `workspaces:read`, `workspaces:write`.

- [ ] **Step 1: Install.** `composer require laravel/passport:^13.14`, publish its migrations, migrate, run `php artisan passport:keys`. Add key generation to the `composer setup` script only when `storage/oauth-private.key` is missing, because the command fails if keys exist.
- [ ] **Step 2: Write the failing tests.** Use real tokens from `POST /oauth/token` or `$user->createToken()`, not `Passport::actingAs`. Register a throwaway route in the test with `['api', 'principal']` that returns the principal's type and id. Call `Auth::forgetGuards()` between requests that use different tokens.
  - `MachineTokenTest`
    - `issues a token that identifies the machine client`: type `client`, id equals the client id.
    - `returns 401 for a wrong secret`.
    - `does not grant scopes the client was not given`: a client created with `workspaces:read` requests `workspaces:read clients:write`; Passport drops the extra scope silently, so a route behind `CheckToken::using('clients:write')` returns 403 with the resulting token. Repeat with scope `*`.
    - `returns 401 after the client is revoked`, using a token issued before revocation.
  - `UserTokenTest`
    - `identifies the user`: type `user`, id equals the user id as a string.
    - `returns 401 without a token` and `returns 401 for a malformed token`.
    - `returns 401 when the token's user was deleted`.
    - `revokes the current token`: `DELETE /api/v1/token` returns 204; the next request returns 401.
- [ ] **Step 3: Run them.** Expected: FAIL.
- [ ] **Step 4: Configure Passport.** `User` implements `OAuthenticatable` and uses `HasApiTokens`. Add guard `api` with driver `passport` and provider `users`. In `IdentityServiceProvider`, register the scopes and set access tokens to 1 hour, refresh tokens to 30 days and personal access tokens to 30 days. Register `routes/api.php` in `bootstrap/app.php` with prefix `api/v1`.
- [ ] **Step 5: Implement `AuthenticatePrincipal`**, extending Passport's `ValidateToken` so that its `validateToken()` supplies the `AccessToken`. Call `Auth::shouldUse('api')` first. If the guard has a user, the principal is that user. Otherwise it is a client only when `Auth::guard('api')->client()` exists **and** has the `client_credentials` grant. Anything else throws `AuthenticationException`.
- [ ] **Step 6: Implement `PassportMachineClients`** on Passport's `ClientRepository`, saving the allowed scopes on the client. `create()` throws `InvalidArgumentException` for scopes outside `MachineScopes::ALL`. Add the token revocation controller and route.
- [ ] **Step 7: Run the tests and the architecture test.** Expected: PASS.
- [ ] **Step 8: Commit** `feat: authenticate users and machines with Passport`.

### Task 4: OAuth consent page

**Files:**
- Create: `resources/js/pages/oauth/authorize.tsx`
- Modify: `IdentityServiceProvider.php`, `resources/js/app.tsx` (`oauth/*` uses `AuthLayout`)
- Test: `tests/Feature/Modules/Identity/AuthorizationCodeTest.php`

**Interfaces:**
- Consumes: `Scopes::ALL`.
- Produces: Inertia page `oauth/authorize` with props `client: {id, name}`, `scopes: {id, description}[]`, `state`, `authToken`, `csrfToken`.

- [ ] **Step 1: Write the failing tests.**
  - `shows the client name and requested scopes`: `assertInertia` on the component, `client.name` and `scopes.0.id`.
  - `exchanges an approved request for a scoped token`: the full PKCE flow with a public client ends in a token that returns 200 on a `workspaces:read` route and 403 on a `workspaces:write` route.
  - `returns access_denied to the client when the user declines`: redirect contains `error=access_denied`.
  - `sends guests to the login page`.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Register the page through `Passport::authorizationView()` with a closure returning an Inertia response. The page uses two plain HTML `<form method="post">` elements, not Inertia's `<Form>`: approval redirects to another origin, which an XHR visit cannot follow. Both send `_token`, `state`, `client_id` and `auth_token`; the decline form adds `_method=DELETE`. Use the existing `Button` component and the labels "Authorize" and "Cancel".
- [ ] **Step 4: Run the tests, `npm run check` and `npm run types:check`.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add OAuth consent page`.

### Task 5: Tenant endpoints and request context

**Files:**
- Create: Tenancy `Contracts/TenantAccess.php`, `Services/CurrentTenantAccess.php`, `Http/Middleware/EstablishTenantContext.php`, `Http/Controllers/TenantController.php`, `Http/Requests/StoreTenantRequest.php`, `Http/Resources/TenantResource.php`, `routes.php`
- Modify: `bootstrap/app.php` (middleware priority), `routes/api.php`
- Test: `tests/Feature/Modules/Tenancy/{TenantEndpointsTest,EstablishTenantContextTest}.php`

**Interfaces:**
- Consumes: `TenantContext`, request attribute `principal`.
- Produces: route middleware alias `tenant`, and:

```php
interface TenantAccess
{
    /** The current user's role; null for machine clients. */
    public function role(): ?TenantRole;

    /** True for owners and admins, and for machine clients, whose limits are their scopes. */
    public function canManage(): bool;
}
```

| Route | Scope | Result |
| --- | --- | --- |
| `GET /tenants` | `tenants:read` | the principal's tenants |
| `POST /tenants` | `tenants:write` | users only; the creator becomes owner; 201 |
| `GET /tenants/{tenant}` | `tenants:read` | 200 |

- [ ] **Step 1: Write the failing tests.**
  - `TenantEndpointsTest`
    - `creates a tenant owned by the caller`: 201, `data.type` is `tenants`, and the membership has role `owner`.
    - `requires a name`: 422 on `name`.
    - `returns 403 when a machine client creates a tenant`.
    - `lists only the caller's tenants`, for a user and for a machine client.
    - `returns 403 without the required scope`.
  - `EstablishTenantContextTest`
    - `returns 404 for a tenant the user does not belong to`.
    - `returns 404 for a machine client of another tenant`.
    - `returns 404 for a tenant id that is not a UUID`.
    - `returns the same 404 body for an unknown and a forbidden tenant`.
    - `rolls back writes when the request fails`: a throwaway tenant route renames the tenant, then throws; the response is 500 and the name is unchanged.
    - `does not carry the tenant into the next request`: after a tenant request, `Tenant::count()` is 0.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement `EstablishTenantContext`.** Inside `TenantContext::run($tenantId, ...)`, look up the principal's membership or active API client with an explicit id filter, abort with 404 if there is none, record the role in the scoped `CurrentTenantAccess`, then call `$next`. If the returned response has a non-null `exception` property, roll back by throwing a private exception that carries the response, and catch it outside `run()` to return that response.
- [ ] **Step 4: Set the middleware priority.** `principal`, then `tenant`, both before `SubstituteBindings`. Otherwise route models are looked up before the tenant is set and always return 404.
- [ ] **Step 5: Implement the controller, request (`name`: required, string, max 255) and resource (`name`, `created_at`).** Creation generates the UUID first, then inserts the tenant and owner membership inside `run($newId)`, because the policy checks inserted rows as well. Listing uses `asPrincipal()`.
- [ ] **Step 6: Run the tests.** Expected: PASS.
- [ ] **Step 7: Commit** `feat: add tenant endpoints with per-request tenant context`.

### Task 6: Members

**Files:**
- Create: Tenancy `Http/Controllers/MemberController.php`, `Http/Requests/{StoreMemberRequest,UpdateMemberRequest}.php`, `Http/Resources/MemberResource.php`, `Policies/MembershipPolicy.php`, `Contracts/SoleOwnerCheck.php`, `Services/DatabaseSoleOwnerCheck.php`
- Modify: Tenancy `routes.php`, `app/Http/Controllers/Settings/ProfileController.php`
- Test: `tests/Feature/Modules/Tenancy/{MemberEndpointsTest,MembershipPolicyTest}.php`, `tests/Feature/Settings/ProfileUpdateTest.php`

**Interfaces:**
- Consumes: `TenantContext`, `TenantAccess`.
- Produces: `SoleOwnerCheck::isSoleOwnerOfAnyTenant(int $userId): bool`.

Routes under `/tenants/{tenant}/members`: `GET` (`members:read`); `POST` with `email` and `role`, `PATCH /{member}` with `role`, and `DELETE /{member}` (all `members:write`). `{member}` is the membership id.

Permissions: every member can list. Owners and admins can add, change and remove. Only an owner can grant, change or remove the owner role. Any member can remove themselves. The last owner cannot be removed or demoted.

- [ ] **Step 1: Write the failing tests.**
  - `MembershipPolicyTest`: a dataset covering the matrix above for owner, admin and member.
  - `MemberEndpointsTest`
    - `lists members of the current tenant only`, with a user who belongs to both tenants.
    - `adds an existing user by email`: 201, and matches a differently cased email.
    - `rejects an unknown email`: 422, "No user has this email address."
    - `rejects a user who is already a member`: 422, "This user is already a member."
    - `returns 403 when a member adds someone`.
    - `returns 403 when an admin grants the owner role`.
    - `returns 404 for a membership in another tenant`.
    - `refuses to remove or demote the last owner`: 422, "A tenant must keep at least one owner."
  - `ProfileUpdateTest`: `a sole tenant owner cannot delete their account`: error on `password`, "Transfer ownership of your tenants before deleting your account.", and the user still exists.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Lock the tenant's owner rows with `lockForUpdate()` before the last-owner check, so two owners cannot remove each other at the same moment. `DatabaseSoleOwnerCheck` lists the user's owned tenants through `asPrincipal()`, then counts the owners of each inside its own `run()`. `MemberResource` exposes `role`, `name`, `email` and `created_at`.
- [ ] **Step 4: Run the tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: manage tenant members and roles`.

### Task 7: API clients

**Files:**
- Create: Tenancy `Http/Controllers/ApiClientController.php`, `Http/Requests/StoreApiClientRequest.php`, `Http/Resources/ApiClientResource.php`
- Modify: Tenancy `routes.php`
- Test: `tests/Feature/Modules/Tenancy/ApiClientEndpointsTest.php`

**Interfaces:**
- Consumes: `MachineClients`, `MachineScopes::ALL` (for validation), `TenantAccess`.

Routes under `/tenants/{tenant}/api-clients`: `GET` (`clients:read`), `POST` with `name` and `scopes` (`clients:write`), `DELETE /{apiClient}` (`clients:write`). Owners and admins only. Machine clients can never hold these scopes.

- [ ] **Step 1: Write the failing tests.**
  - `returns the secret once, on creation`: 201 with `meta.client_secret` and `data.attributes.client_id`; the secret is absent from the list response.
  - `creates credentials that work for this tenant only`: a token issued from them returns 200 on its own tenant and 404 on another.
  - `rejects scopes a machine may not hold`: `clients:write` returns 422 on `scopes.0`.
  - `stops working when revoked`: `DELETE` returns 204, a token issued earlier returns 401, and the client is no longer listed.
  - `returns 403 for a plain member`.
  - `returns 404 for another tenant's client`.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The OAuth client and the `api_clients` row are created in the request's single transaction. Deletion sets `revoked_at` and calls `MachineClients::revoke()`; the list shows only active clients.
- [ ] **Step 4: Run the tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: manage tenant API clients`.

### Task 8: Workspaces, isolation proof and README

**Files:**
- Create: Workspaces module (`Database/Migrations`, `Models/Workspace.php`, `Http/Controllers/WorkspaceController.php`, `Http/Requests/{StoreWorkspaceRequest,UpdateWorkspaceRequest}.php`, `Http/Resources/WorkspaceResource.php`, `Policies/WorkspacePolicy.php`, `WorkspacesServiceProvider.php`, `routes.php`), its factory, `README.md`
- Modify: `bootstrap/providers.php`, `routes/api.php`, `CLAUDE.md`
- Test: `tests/Feature/Modules/Workspaces/WorkspaceEndpointsTest.php`, `tests/Feature/TenantIsolationTest.php`

**Interfaces:**
- Consumes: `BelongsToTenant`, `RowLevelSecurity::enable()`, `TenantAccess::canManage()`, middleware `principal` and `tenant`.
- Table `workspaces`: `id uuid`, `tenant_id` (cascade), `name`, `slug`, timestamps, unique `(tenant_id, slug)`, and unique `(tenant_id, id)` for later composite foreign keys.

Routes: `apiResource` under `/tenants/{tenant}/workspaces`. Reads need `workspaces:read`, writes `workspaces:write`. Every member can read; `canManage()` is required to write. `slug` is required on creation, matches `^[a-z0-9]+(?:-[a-z0-9]+)*$`, has a maximum of 63 characters and cannot change afterwards.

- [ ] **Step 1: Write the failing tests.**
  - `WorkspaceEndpointsTest`: `creates`, `lists`, `shows`, `renames` and `deletes` a workspace, each asserting the response and the stored state; `returns 403 when a plain member writes`; `lets a machine client with workspaces:write create a workspace`; `rejects a slug already used in this tenant` (422 on `slug`); `allows the same slug in another tenant` (201).
  - `TenantIsolationTest`, the spec's dedicated proof. The caller owns tenant A; tenant B has a member, an API client and a workspace.
    - `returns 404 for every route of another tenant`: collect all registered routes containing `{tenant}` and call each with B's ids, so new routes are covered automatically. Also assert that the collection is not empty.
    - `returns 404 when another tenant's record is used under the caller's own tenant`: the routes that also have a nested parameter, with A as the tenant and B's nested ids.
    - `leaves the other tenant's data unchanged`: B's rows are identical before and after.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement the module.** Slug uniqueness uses a normal `unique` rule, which RLS already limits to the tenant. In `bootstrap/app.php`, render `UniqueConstraintViolationException` as 409 for API requests, to cover two simultaneous creates.
- [ ] **Step 4: Run the full check.** `composer ci:check`. Expected: exit 0.
- [ ] **Step 5: Prove that the isolation tests can fail.** Temporarily comment out the `RowLevelSecurity::enable('workspaces')` call, run `RowLevelSecurityTest` and `TenantIsolationTest`, confirm failures, restore the call and rerun to green.
- [ ] **Step 6: Write the docs.** `README.md`: what Keystone is, local setup (Docker, `composer setup`, `composer dev`), how tenant isolation works in one short section, and milestone status that lists only finished work. In `CLAUDE.md`, replace the "Current state vs. target" and SQLite notes with the module rules, both database connections and the `--database=pgsql_owner` requirement.
- [ ] **Step 7: Commit** `feat: add workspaces and prove tenant isolation`.

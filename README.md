# Keystone

A backend that many organisations (tenants) share. Each tenant has members, API clients and workspaces, and PostgreSQL itself keeps their data apart.

Built with PHP 8.5, Laravel 13, PostgreSQL 17, PgBouncer and Laravel Passport.

## Local setup

You need PHP 8.5 with `pdo_pgsql`, Composer, Node 22 and Docker.

```bash
docker compose up -d --wait   # PostgreSQL and PgBouncer
composer setup                # dependencies, .env, keys, migrations, assets
composer dev                  # server, queue worker and Vite
```

Run every check that CI runs with `composer ci:check`. The tests use the `keystone_test` database, so Docker must be running.

## How tenants are isolated

- Every table with tenant data has row-level security, with `FORCE` so that it applies to the table's owner as well.
- The app connects as `keystone_app`, a role that owns no tables and cannot bypass those rules. Only migrations use the owner role.
- Each tenant request runs in one transaction that carries the tenant id as a transaction-local setting, which is safe with PgBouncer. Without it, queries return nothing.
- A request for a tenant you do not belong to gets the same 404 as one that does not exist.

`tests/Feature/TenantIsolationTest.php` calls every tenant route with another tenant's ids and checks that nothing is found or changed. New routes are included automatically.

## API

All routes are under `/api/v1` and need a Passport token with the right scope. Users sign in through the authorization code flow with PKCE. Machines use client credentials, created by a tenant's owner or admin under `/tenants/{tenant}/api-clients`.

Run `php artisan route:list --path=api` to see every route.

## Status

- [x] Milestone 1: modules, tenancy, row-level security and Passport
- [ ] Milestone 2: outbox, Kafka relay, safe consumers, read models and notifications
- [ ] Milestone 3: OpenAPI spec, rate limits, usage metering and audit log
- [ ] Milestone 4: Octane with FrankenPHP, caching, read replica and state-leak tests
- [ ] Milestone 5: OpenTelemetry, dashboards, service-level objectives and load tests
- [ ] Milestone 6: Terraform for AWS, blue-green releases and zero-downtime migrations
- [ ] Milestone 7: architecture diagram, decision records and demo

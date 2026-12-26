# Milestone 6: AWS, Blue-Green Releases and Zero-Downtime Migrations Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Describe all of Keystone's AWS infrastructure in Terraform, release new versions without downtime, and make a migration that would break the running version fail in CI.

**Architecture:** CloudFront gives the public HTTPS address and reaches an internal load balancer in private subnets. ECS Fargate runs the web server, the relay, four consumers and the scheduler from one image. RDS PostgreSQL has one read replica, ElastiCache holds the cache and limits, and MSK carries the events. A release first runs migrations as a one-off task, then the workers, then a blue-green switch of the web service that goes back by itself when an alarm fires.

**Tech Stack:** Terraform 1.17, hashicorp/aws 6.75, terraform-aws-modules (vpc 6.9, ecs 7.9, alb 10.5, rds 7.2), ECS native blue-green deployments, GitHub Actions with OIDC.

**Spec:** the Keystone build plan (kept outside this repository), milestone 6 ("Terraform for AWS, ECS deploys, blue-green releases, zero-downtime migrations") and its security and delivery sections: Secrets Manager and never secrets in the repository; stateless containers on Fargate behind a load balancer, autoscaling on CPU and request count; all infrastructure in Terraform, staging and production separate; add, backfill in batches, then remove; blue-green deploys from GitHub Actions; AWS runs only for a demo and is removed afterwards.

## Global Constraints

- **Nothing in Tasks 1 to 6 creates an AWS resource or needs an AWS account.** Terraform runs in Docker, with `validate` and `test` against a mocked provider.
- Task 7 is the only one that costs money. It needs its own approval, and the owner of the account creates the account and enters every credential.
- No secret in the repository, in a Terraform variable, in the state, in an image or in a log.
- No AWS access keys in GitHub. Deploys use a short-lived role that only the matching GitHub environment of this repository can assume.
- Deploys start by hand (`workflow_dispatch`), never from a push.
- `docker compose up` and development on Windows keep working without changes to `.env`.
- The version that is running must keep working on the next version's schema.

## Decisions

1. **CloudFront in front of an internal load balancer.** Bearer tokens need HTTPS, and a certificate for a load balancer needs a domain. CloudFront has an HTTPS address without one, and nothing in the VPC is reachable from the internet. Nothing is cached except `/build/*`.
2. **MSK with two small brokers, TLS and SCRAM passwords.** The spec names no hosted Kafka. IAM sign-in would need code that `rdkafka` does not have. Topics are created by a command, not automatically.
3. **PgBouncer as a sidecar in each task that uses the app role.** The app relies on `SET LOCAL` with transaction pooling, which is exactly what is tested today. RDS Proxy would be a second, untested pooler.
4. **An Artisan command creates the database roles,** run once with the RDS administrator's password. The app, relay and owner keep the limits that `init.sql` gives them locally.
5. **Only the web service is blue-green.** Workers have no traffic to switch, and handle repeated events safely, so they use rolling updates.
6. **Workers are deployed before the web service,** so that a consumer knows a new event type before the first one is sent.
7. **Scaling on request count uses our own metric,** requests divided by running tasks. AWS does not support its built-in request metric with blue-green deployments.
8. **Staging and production are separate folders with separate state,** both calling one module. Staging uses single instances; production uses two zones, deletion protection and longer backups.
9. **CloudWatch holds logs and alarms on AWS.** The Grafana stack stays local. Telemetry can be pointed at a collector later with two variables.
10. **`audit:verify` logs the newest hash of every tenant.** On AWS that lands outside the database, so cutting off the newest entries becomes visible. This closes a leftover of milestone 3 that was marked as needed before production.
11. **Region `ap-south-1` (Mumbai)** by default, as a variable.

## Review Focus

1. **A release fails half way:** the migration fails, the new web tasks never become healthy, or errors rise after the switch. Expected: the old version keeps serving, and the workflow ends red. (Tasks 4 and 5)
2. **The caller's address and scheme behind two proxies.** Expected: login limits use the real client, a forged `X-Forwarded-For` changes nothing, and links use `https`. (Task 1)
3. **A task is stopped during a request or an event.** Expected: the request finishes and no event is lost. (Task 1)
4. **A migration waits for a lock on a busy table.** Expected: it gives up after seconds instead of blocking every request behind it. (Task 2)
5. **A pull request from a fork, or another branch, tries to deploy.** Expected: AWS refuses the role. (Task 5)

## File Structure

```
app/Database/MigrationSafety.php             finds unsafe statements in migrations
app/Modules/Tenancy/Console/CreateTopics.php
app/Console/Commands/PrepareDatabase.php     roles, ownership, default privileges
app/Modules/Notifications/Console/RecountUsage.php
infra/modules/keystone/                      network, data, services, delivery, alarms
infra/modules/keystone/tests/*.tftest.hcl    tests with a mocked provider
infra/environments/{staging,production}/
infra/bootstrap/                             state bucket, image registry, GitHub's identity provider
infra/terraform.sh                           runs Terraform in Docker
.github/workflows/{infra,deploy}.yml
```

---

### Task 1: Make the app ready for AWS

**Files:** `bootstrap/app.php`, `config/{database,kafka,octane}.php`, `docker/app/start.sh`, `PrepareDatabase`, `CreateTopics`, `VerifyAudit`

**Interfaces — Produces:** `db:prepare`, `events:topics`, the variables `TRUSTED_PROXIES`, `KAFKA_*`, `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY`.

- [ ] **Step 1:** Failing tests: with `TRUSTED_PROXIES` set to a network, a request through two proxies has the client's address and `https`; an address that the client adds in front is ignored; without the variable no header is trusted.
- [ ] **Step 2:** Failing tests for `db:prepare`, on a temporary database with an administrator that is **not** a superuser, as on RDS: it creates the three roles without `SUPERUSER` or `BYPASSRLS`, a second run changes only the passwords, migrations then run, and `DatabaseRoleTest`'s checks hold.
- [ ] **Step 3:** Failing tests for `events:topics`: it creates both topics with the given partitions and copies, and leaves existing ones alone.
- [ ] **Step 4:** Failing test: `audit:verify` logs length and newest hash per tenant, and no personal data. A missing `AUDIT_KEY` stops the audit consumer at the start, instead of rejecting every event.
- [ ] **Step 5:** Failing image test: `SIGTERM` during a slow request lets it finish within the time limit; `SIGTERM` during an event leaves it applied exactly once.
- [ ] **Step 6:** Implement. Expected: PASS. Commit `feat: run behind proxies and on managed services`.

### Task 2: Zero-downtime migrations

**Files:** `MigrationSafety`, `RecountUsage`, one migration, `tests/Feature/MigrationSafetyTest.php`, `README.md`

- [ ] **Step 1:** Failing tests with real migrations on a real database: dropping or renaming a column or table, changing a type, adding a required column without a default, setting `NOT NULL`, and creating an index without `CONCURRENTLY` on an existing table are each reported; the same on a table created in the same migration is not.
- [ ] **Step 2:** Implement `MigrationSafety`, which reads the SQL that `--pretend` gives. A migration that removes something passes only with a constant that names the release in which the code stopped using it. Check every migration since milestone 5.
- [ ] **Step 3:** Give migrations a `lock_timeout` of 5 seconds. Test: while another connection holds the table, the migration fails in time and changes nothing.
- [ ] **Step 4:** Add the index that `events:prune` lacks on `outbox.published_at`, with `CONCURRENTLY`. Test that writes continue meanwhile.
- [ ] **Step 5:** Failing tests for `usage:recount`, which fills the counts of tenants older than milestone 2: it works in batches with a transaction per tenant, continues after an interruption, gives the same result twice, and stays correct while events are waiting or being applied.
- [ ] **Step 6:** Implement. Document add, backfill, remove over three releases. Commit `feat: keep migrations safe for the running version`.

### Task 3: The old version on the new schema, in CI

**Files:** `.github/workflows/tests.yml`, `tests/load/compatibility.sh`

- [ ] **Step 1:** For each pull request, migrate with the new code and run the base branch's image on that schema: read, create, change and delete through the API, with its relay and consumers. Fail on any 5xx or lost event.
- [ ] **Step 2:** Prove it: a pull request that renames a used column fails.
- [ ] **Step 3:** Commit `ci: run the previous version on the new schema`.

### Task 4: The infrastructure in Terraform

**Files:** `infra/**`, `.github/workflows/infra.yml`

- [ ] **Step 1:** Failing `terraform test` cases with a mocked provider: the database, cache and brokers are not public and are encrypted; no security group allows the internet in; each task gets only its own secrets, and only the migration task the owner's password; the web service uses `BLUE_GREEN` with alarms that roll back; production has deletion protection, two zones and backups, staging does not; the GitHub role trusts only this repository and environment.
- [ ] **Step 2:** `infra/bootstrap`: an encrypted, versioned state bucket with S3's own locking, the image registry with immutable tags and scanning, GitHub's identity provider.
- [ ] **Step 3:** Network, security groups and data services. Terraform creates empty secrets; `infra/secrets.sh` generates the values and writes them directly to Secrets Manager, so the state never holds them.
- [ ] **Step 4:** ECS cluster, services, one-off task, autoscaling (web: CPU 60% and requests per task; 2 to 6 tasks), log groups with a retention.
- [ ] **Step 5:** CloudFront, internal load balancer with a production and a test listener, alarms for 5xx, p95, unhealthy tasks, broker lag and database storage, and a monthly budget alarm.
- [ ] **Step 6:** CI runs `fmt`, `validate`, `test` and a security scan without credentials. Commit `feat: describe the AWS infrastructure in Terraform`.

### Task 5: Deploys from GitHub Actions

**Files:** `.github/workflows/deploy.yml`, `infra/deploy.sh`, `tests/deploy/deploy.test.sh`

- [ ] **Step 1:** Failing tests of `deploy.sh` with a fake `aws` command: the order is migrate, workers, web; a failed migration deploys nothing; a web deployment that AWS rolls back ends with an error; the same version twice does nothing.
- [ ] **Step 2:** Implement it. Images are named by commit and referred to by digest.
- [ ] **Step 3:** The workflow: build once, deploy to staging, check it, then wait for approval before production receives the same image. One deploy per environment at a time.
- [ ] **Step 4:** Commit `ci: deploy with blue-green releases`.

### Task 6: Documentation

- [ ] **Step 1:** README: a diagram, how to create, release, roll back and destroy, what it costs per hour, and what has and has not been run on real AWS.
- [ ] **Step 2:** Run all checks and the image tests. Commit `docs: document milestone 6`.

### Task 7: A demo on real AWS (needs its own approval)

- [ ] **Step 1:** Show the plan's resource list and the expected cost. Ask.
- [ ] **Step 2:** Create staging, deploy, then deploy a second version under constant load and record failed requests. Deploy a broken version and record the rollback.
- [ ] **Step 3:** Destroy everything, and check that nothing billable is left. Publish the results in the README.

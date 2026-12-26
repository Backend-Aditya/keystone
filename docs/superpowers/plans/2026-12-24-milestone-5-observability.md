# Milestone 5: Observability Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Follow any request from the API through Kafka to every consumer, know when the service misses its objectives, and stop slower code from being merged.

**Architecture:** The app image sends traces and logs over OTLP to one local container that holds Grafana, Tempo, Loki and Prometheus. The trace context is stored beside each outbox event and travels as Kafka headers. Prometheus scrapes the web server and Redpanda, and evaluates two objectives and three pipeline alerts. CI load-tests the pull request's image against the base branch's image.

**Tech Stack:** open-telemetry/sdk 1.21, exporter-otlp 1.8, opentelemetry-auto-laravel 1.12, ext-opentelemetry 1.5, grafana/otel-lgtm 0.44.0, promtool, k6.

**Spec:** the Keystone build plan (kept outside this repository), milestone 5 ("OpenTelemetry, Grafana dashboards, SLOs and alerts, k6 in CI") and its observability section: traces follow a request through HTTP, queue jobs and Kafka consumers; metrics and logs link to the trace id; two objectives, availability and p95 latency, with alerts; a k6 test in CI fails the build if p95 gets worse.

## Global Constraints

- Telemetry is off unless `OTEL_SDK_DISABLED=false`. Without the extension the app behaves exactly as before, so development on Windows needs nothing new.
- Telemetry never fails or noticeably delays a request, even if the collector is down or frozen.
- No secret or personal value leaves the app in telemetry: no query strings, tokens, authorization headers, emails or SQL values.
- Trace context is request state. Nothing of it may remain for the next request on an Octane worker, or the next message of a consumer.
- Every published port binds to 127.0.0.1. The monitoring stack is in the compose profile `monitoring`, never started by a plain `docker compose up`.
- The event payload and `AuditHash` do not change.

## Decisions

1. **The extension goes only into the image.** Tests of the automatic hooks therefore run against the image, in `tests/Octane`; everything else is tested in the normal suite with an in-memory exporter.
2. **Redaction happens in the app**, in exporters that wrap the OTLP ones, because data that left the process is out of our control.
3. **The outbox gets a nullable `trace_context` column.** The relay sends it as the `traceparent` header. The payload stays as it is, so the audit log and old events are unaffected.
4. **Consumers continue the request's trace.** One trace therefore shows the request, the relay and all four consumers.
5. **The objectives are measured at the web server**, from Caddy's metrics. A request that times out never finishes its trace, so traces would hide exactly the failures that matter.
6. **Metrics and health checks get their own port, 9100**, which compose does not publish. Constant health checks on the API's port would make availability look better than it is.
7. **Objectives, over 30 days:** 99.9% of API requests do not end in a 5xx, and 95% take less than 250 ms.
8. **Alerts use burn rates** over two windows: fast (14.4 times the budget, over 1 hour and 5 minutes) and slow (6 times, over 6 hours and 30 minutes). They are visible in Grafana; no messages are sent, because no channel has been chosen.
9. **Three pipeline alerts:** the oldest unpublished event is over 2 minutes old (or the relay stopped reporting), a consumer is over 1,000 events behind, a new dead letter arrived.
10. **CI compares two images on the same runner,** alternating between them three times. The build fails if the median p95 is more than 20% and more than 5 ms worse. A fixed limit would mostly measure the runner.
11. **Every request is traced locally.** `OTEL_TRACES_SAMPLER_ARG` lowers the share in production.

## Review Focus

1. **The collector hangs instead of refusing connections.** Expected: response times stay normal and workers do not pile up. (Task 1)
2. **A request throws or times out; then another tenant uses the same worker.** Expected: a new trace, unrelated to the first. (Task 1)
3. **A password reset link, an OAuth callback or a failing query with an email in it.** Expected: the value appears in no span or log. (Task 1)
4. **Events saved before this milestone, or with a malformed trace context.** Expected: published and consumed normally, in a new trace. (Task 2)
5. **No traffic at all, or the relay is down.** Expected: no false alarm from dividing by zero, and an alarm because the relay's metric is missing. (Task 4)

## File Structure

```
app/Telemetry/
    register.php                       registers the exporters, before the SDK starts
    Redactor.php                       removes secrets from attributes and messages
    RedactingSpanExporter.php          wraps the OTLP span exporter
    RedactingLogExporter.php           wraps the OTLP log exporter
    Telemetry.php                      spans, current trace context, gauge, flush
app/Modules/Tenancy/Database/Migrations/2026_12_24_100000_add_trace_context_to_outbox_table.php
docker/monitoring/                     Prometheus config, rules, rule tests, Grafana dashboard
tests/Unit/Telemetry/, tests/Feature/TelemetryTest.php, tests/Octane/TracingTest.php
tests/load/compare.sh
```

---

### Task 1: Traces and logs that are safe to send

**Files:** `composer.json`, `Dockerfile`, `app/Telemetry/*`, `config/octane.php`, `tests/Unit/Telemetry/RedactorTest.php`, `tests/Feature/TelemetryTest.php`, `tests/Octane/TracingTest.php`

**Interfaces — Produces:**
- `Redactor::attributes(array $attributes): array`, `Redactor::text(string $text): string`
- `Telemetry::span(string $name, Closure $callback, ?string $parent = null, int $kind = SpanKind::KIND_INTERNAL): mixed` ends the span and detaches its scope even if the callback throws
- `Telemetry::traceParent(): ?string`, `Telemetry::gauge(string $name, float $value): void`, `Telemetry::flush(): void`
- Exporter name `keystone`, for `OTEL_TRACES_EXPORTER` and `OTEL_LOGS_EXPORTER`

- [ ] **Step 1:** Require the three packages, allow the Composer plugin `tbachert/spi`, and update `spomky-labs/pki-framework` to 1.6.5 (GHSA-p4fv-3wh4-fgcj). Run the suite. Expected: still green.
- [ ] **Step 2:** Failing `RedactorTest`, with a dataset: `url.full` and `url.query` lose the query string; `/reset-password/{token}` loses the token; `Bearer …`, JWTs, `client_secret=…` and email addresses become `[redacted]`; the bindings in a `QueryException` message are removed; `http.route`, status codes and tenant ids are unchanged.
- [ ] **Step 3:** Implement `Redactor` and both exporters. Register them in `register.php`, loaded through Composer's `autoload.files`. Expected: PASS.
- [ ] **Step 4:** Failing `TelemetryTest`, with the in-memory exporter: a throwing callback still ends the span with an error and leaves no active span; a malformed parent starts a new trace; a queued job is in the trace that dispatched it; with the SDK disabled every method does nothing.
- [ ] **Step 5:** Implement `Telemetry`. Expected: PASS.
- [ ] **Step 6:** Install the extension in the image. Export in a batch after the response (`RequestTerminated`), with `OTEL_EXPORTER_OTLP_TIMEOUT` at 1 second, and stop trying for 30 seconds after a failure.
- [ ] **Step 7:** `tests/Octane/TracingTest.php`, against a small OTLP receiver started by the test: two requests on one worker, the first failing, give two unrelated traces; a caller's `traceparent` is continued; with a receiver that accepts and never answers, the median response time stays within 20 ms of the median without telemetry, and no request fails.
- [ ] **Step 8:** Commit `feat: trace requests without leaking secrets`.

### Task 2: One trace from the request to every consumer

**Files:** the migration, `OutboxTenantEvents`, `OutboxRelay`, `ConsumeEvents`, `DeadLetterReplay`, `tests/Feature/EventTracingTest.php`

**Interfaces — Consumes:** `Telemetry::span()`, `Telemetry::traceParent()`.

- [ ] **Step 1:** Failing tests with real Kafka: an event recorded inside a span, relayed and consumed by all four consumers gives spans that share one trace id, with `messaging.system`, topic, consumer and event type as attributes; an event without a trace context, or with a malformed one, is published and applied; two events of different traces in one run do not mix; the published payload is byte for byte what it was; a replayed dead letter keeps its header.
- [ ] **Step 2:** Add the column (`string`, 55 characters, nullable) and check that `keystone_relay` can read it but still not the tenant tables (`DatabaseRoleTest`).
- [ ] **Step 3:** Implement: `record()` stores `traceParent()`, the relay sends the header, the consumer wraps `apply()` in a consumer span. Long-running commands flush after each batch or message, at most every 5 seconds.
- [ ] **Step 4:** Run the event tests again. Expected: PASS, and the crash tests of milestone 2 still pass.
- [ ] **Step 5:** Commit `feat: carry the trace through Kafka`.

### Task 3: The monitoring stack and the workers

**Files:** `compose.yaml`, `docker/monitoring/prometheus.yaml`, `docker/app/healthcheck.sh`, `Dockerfile`, `config/octane.php`

- [ ] **Step 1:** Add the services `relay`, `consumer-activity`, `consumer-usage`, `consumer-notifications`, `consumer-audit` and `scheduler` to the profile `app`, from the same image, with `restart: unless-stopped`. Their health check looks at the process instead of a web server that they do not run.
- [ ] **Step 2:** Give no container except a one-off migration the database owner's password. Test: `docker compose --profile app config` shows an empty `DB_OWNER_PASSWORD` for each of them.
- [ ] **Step 3:** Serve `/metrics` and `/up` on port 9100 through `CADDY_EXTRA_CONFIG`, and move the health check there. Test: port 9100 answers inside the network, `/metrics` on port 8000 is a 404, and health checks do not change the API's request count.
- [ ] **Step 4:** Add `grafana/otel-lgtm:0.44.0` in the profile `monitoring`, on `127.0.0.1:3000`, with a 1.5 GB memory limit. Scrape `app:9100` and `redpanda:9644/public_metrics`.
- [ ] **Step 5:** Check by hand: create a workspace through the API; find its trace in Tempo with the relay and four consumers; open a log line in Loki from that trace. Record the result in the ledger.
- [ ] **Step 6:** Commit `feat: run the workers and the monitoring stack in Docker`.

### Task 4: Objectives, alerts and a dashboard

**Files:** `docker/monitoring/rules.yaml`, `rules.test.yaml`, `dashboard.json`, `RelayEvents`, `.github/workflows/tests.yml`

**Interfaces — Consumes:** `Telemetry::gauge()`. **Produces:** the metric `keystone_outbox_oldest_seconds`.

- [ ] **Step 1:** Failing `promtool` tests: 2% errors fire the fast alert within 5 minutes; 0.7% fire only the slow one; 0.05% fire nothing; slow requests do the same for latency; no traffic fires nothing; a missing outbox metric fires after 5 minutes; 1,001 events of lag fire and 999 do not; one new dead letter fires.
- [ ] **Step 2:** Write the recording and alert rules. Expected: PASS.
- [ ] **Step 3:** Failing test: the relay reports the age of the oldest unpublished event, and 0 when there is none. Implement it, every 15 seconds.
- [ ] **Step 4:** Build one dashboard: both objectives with the remaining error budget, request rate, p50/p95/p99, errors, outbox age, lag per consumer, dead letters, worker restarts. Check it in the browser under load.
- [ ] **Step 5:** Check by hand that stopping the relay raises its alert, and that starting it clears the alert.
- [ ] **Step 6:** Run `promtool check rules` and `promtool test rules` in CI. Commit `feat: alert on objectives and a stuck pipeline`.

### Task 5: Load test in CI

**Files:** `tests/load/compare.sh`, `tests/load/tenant-reads.js`, `.github/workflows/load.yml`

- [ ] **Step 1:** Write `compare.sh BASE_IMAGE NEW_IMAGE`: seed once, warm up, alternate the images three times for 20 seconds each, and print both median p95 values. Exit 1 if the new one is over 20% and over 5 ms worse, or if any request failed.
- [ ] **Step 2:** Prove it: the same image twice passes three times in a row; an image with a 20 ms delay in a middleware fails.
- [ ] **Step 3:** Add the workflow for pull requests. It builds the base branch and the pull request, runs the comparison, and writes the numbers into the job summary.
- [ ] **Step 4:** Commit `ci: fail when p95 latency gets worse`.

### Task 6: End-to-end check and documentation

**Files:** `tests/Octane/TracingTest.php`, `.github/workflows/tests.yml`, `README.md`, `CLAUDE.md`

- [ ] **Step 1:** In CI, start the relay and the consumers with the image, change a tenant through the API, and assert that one trace reaches all four consumers.
- [ ] **Step 2:** Measure the cost of telemetry with `compare.sh` (on against off) and publish the result, whatever it is.
- [ ] **Step 3:** Document in the README: starting the stack, the objectives, what each alert means and what to do first, what is redacted, and the limits (no messages are sent, data is local).
- [ ] **Step 4:** Run `composer ci:check` and the image tests. Commit `docs: document milestone 5, with results`.

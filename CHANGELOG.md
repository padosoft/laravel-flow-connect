# Changelog

All notable changes to `padosoft/laravel-flow-connect` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). From v1.0.0, SemVer covers the config schema, the inbound-webhook wire format and classes annotated `@api`; `@internal` classes may change in any release.

## [Unreleased]

## [2.2.0] — 2026-12-30

Embedded-mode compatibility with [`padosoft/laravel-flow`](https://github.com/padosoft/laravel-flow) 3.2. Additive for hosts that stay on the owned store. Requires core `^3.2` (`DeclaresExternalEffects`, `TenantStamp`).

### Added

- **`connect.http.request` implements `Node\DeclaresExternalEffects`**: in embedded mode the HTTP call runs with no open store transaction (close, call, reopen, write the node row). An already-open host transaction refuses the call. Owned mode is unchanged.
- Optional **`context`** on `schedule_triggers`, `event_triggers` and webhook `triggers`. After the webhook signature is verified, the mapper and `Flow::dispatch()` run inside `ExecutionContextResolver::restore()`. The tenant is taken only from that config `context` (or from the tenant already active in the process). It is never read from the webhook payload, headers or event object. In embedded mode an explicit `context` must contain exactly one non-empty tenant string among `tenant`, `org_id` and `persistence.tenant_key`; disagreeing keys fail the trigger. `TriggerContext` always restores the previous `ArrayTenantStamp` value afterwards.
- **`TriggerBinding::$config['context']`**: only in embedded mode, `TriggerDispatcher` restores it before the gate, the idempotency lookup and `dispatchDefinition()`. A restore failure fails that binding and the scan continues. In owned mode `config` stays free-form host data and `context` is ignored. Owned mode also leaves the captured execution context unanalysed, matching 2.1. A numeric tenant string such as `"123"` stays a string.
- **`Contracts\SystemTriggerRepository::bindingsForSystem()`**: embedded schedule listing across tenants, typically on `laravel-flow.embedded.system_connection` (`BYPASSRLS`). If `system_connection` is set and this contract is not bound, `ScheduledTriggerRunner::run()` fails. An embedded schedule binding without a valid `config['context']` is reported as `failed`.
- **`ScheduledTriggerRunner::run()`** applies the RLS guard itself. PostgreSQL row security is detected on `flow_runs` / `flow_run_nodes`, matching core. A host store with its own tables sets `laravel-flow-connect.embedded.row_security` to declare RLS; without that flag those tables are not inspected.
- **`CacheDedupStore`**: in embedded mode only, the claim key includes the current tenant. Owned mode keeps the 2.1 key.

### Fixed

- A reused idempotency key that core 3.1+ answers with the existing run id is reported as `duplicate`, including when the pre-check raced with another worker. This applies in owned and embedded mode.

### Changed

- `TriggerDispatcher` and `ScheduledTriggerRunner` gained optional trailing constructor parameters with a `null` default, resolved from the container, so existing `new` calls keep working.

### Notes

- Owned hosts need no config change. Embedded hosts publish `laravel-flow-embedded-migrations`, bind a tenant-aware `ExecutionContextResolver` that also sets `TenantStamp`, bind `SystemTriggerRepository` when using `system_connection`, and schedule `flow:resume-due-timers` as core 3.2 requires.
- Delay nodes keep using core's timer sweeper; that command already loads runs through `SystemRunLookup`.

## [2.1.0] — 2026-12-20

On-demand and calendar-scheduled procedures. Additive and backward compatible: `TriggerDispatcher::dispatch()` behaves exactly as in 2.0; requires core `^3.0` (no 3.1 API).

### Added

- **`Schedule\CalendarRule`** — `daily`, `weekdays` (ISO days), `monthday` (short months fall on their last day) and `last_business_day` (skips weekends and the dates a `Contracts\HolidayProvider` flags) at a local `HH:MM` in an IANA timezone. `fromArray()`, `errorsFor()` (codes `frequency`, `days`, `day_of_month`, `time`, `timezone`), `toArray()`, `occurrencesBetween()` over `(from, to]` and `nextOccurrences()` (max 50), as UTC instants. Daylight saving time: a missing local time fires at the first valid instant after the gap, an ambiguous one on its first occurrence.
- **`Contracts\HolidayProvider::isHoliday(DateTimeImmutable $localDate): bool`**.
- **`TriggerDispatcher::dispatchBinding(TriggerBinding, TriggerEvent): DispatchReport`** — the steps of `dispatch()` (cycle guard, gate, dedup, idempotency, start, errors) for one binding the caller holds.
- **`Triggers\TriggerTypes`** (`REQUEST = 'richiesta'`, `SCHEDULE = 'orario'`) and **`Triggers\RequestTrigger::fire()`** — start one binding on demand with an idempotency key.
- **`Schedule\ScheduledTriggerRunner::run()`** — fires the schedule bindings due in `(now − window − catch_up, now]`, one event per occurrence with the stable dedup key `{type}:{binding id}:{Y-m-d\TH:i UTC}`; a binding with a missing or invalid `calendar` is reported as `skipped` / `invalid_calendar`.
- Optional command `flow-connect:run-schedules --window=15 --type=orario`.
- **`Support\ScopedRateLimiter::attemptWindow()`** and **`remaining()`** — fixed long windows (e.g. 200 launches a day per customer).

## [2.0.0] — 2026-12-12

Database-driven triggers on top of [`padosoft/laravel-flow`](https://github.com/padosoft/laravel-flow) 3.0 persisted definitions. **Breaking:** requires PHP `^8.5` and core `^3.0`; see [UPGRADE.md](UPGRADE.md).

### Added

- **`TriggerDispatcher::dispatch(TriggerEvent): DispatchReport`** — for every binding the host returns: cycle guard (chain membership and `dispatch.max_chain_depth`), host gate (`skip` / `defer`), dedup claim, then `FlowEngine::dispatchDefinition()` with a stable idempotency key, `metadata` (`binding_id`, `dedup_key`, `chain` plus the binding's own) and the binding's queue. A failing binding is reported as `failed`, its claim released, a warning logged without payload; the others still run. An occurrence whose run already exists (same idempotency key) is reported as `duplicate` with that `runId`.
- **`Jobs\DeferredBindingJob`** — re-evaluates a deferred binding after the requested delay, inside the execution context (tenant) captured at dispatch; stops after `dispatch.max_defers` with reason `defer_limit`; logs each outcome at `info` without payload.
- Value objects `TriggerBinding`, `TriggerEvent`, `GateDecision` (`allow` / `skip` / `defer`), `DispatchReport` (`dispatched` / `skipped` / `deferred` / `duplicate` / `failed`).
- Contracts `TriggerRepository`, `TriggerGate`, `DedupStore` (`claim(TriggerBinding, TriggerEvent): ?string`, `release(string $claimId)`), with standalone defaults `ConfigTriggerRepository`, `AllowAllTriggerGate` and `CacheDedupStore`, bound only when the host has not bound its own.
- **`Support\ScopedRateLimiter::attempt(string $scope, int $perSecond, ?int $perMinute = null): int`** — 0 when allowed, otherwise the seconds to wait.
- Config keys `bindings`, `dedup.store`, `dedup.ttl_seconds`, `dispatch.max_chain_depth`, `dispatch.max_defers`, `dispatch.queue`, `rate_limiter.store`.

### Changed

- Requires PHP `^8.5` (was `^8.3`), `padosoft/laravel-flow ^3.0` (was `^2.6`), `minimum-stability: stable`; declares `illuminate/bus`, `illuminate/database` and `illuminate/queue`.
- CI runs on PHP 8.5 only.

## [1.1.0] — 2026-09-27

Graph nodes for [`padosoft/laravel-flow`](https://github.com/padosoft/laravel-flow). Requires core **`^2.6`** (per-port branching and engine-resumed timers).

### Added

- **`connect.http.request`** — calls an HTTP API through a **named connection**: base URL, auth (`none` / `bearer` / `basic` / `header`), static headers, timeouts, TLS verification, a streamed response-size cap and an optional idempotency header live in `laravel-flow-connect.http.connections`, so a stored graph never carries the connection's own credentials (`query` / `headers` / `body` are ordinary inputs and are stored like any other). An **egress guard** allows a request only when its host equals the connection's host and is on `http.allowed_hosts` (empty = deny all), refuses hosts resolving to loopback / private / link-local / CGNAT / reserved addresses unless `allow_private_network`, never follows redirects and pins the approved address (`CURLOPT_RESOLVE`, best effort against DNS rebinding). `path` cannot leave the connection; a node cannot override `Authorization` / `Host` / `Cookie` / `Content-Length` or inject a header. `connection`, `method` and `path` are `requiresTrusted`; the response is `Untrusted`. Failure messages carry the connection name and status only. No implicit retries.
- **`connect.transform`** — declarative `mapping` of paths, templates, literals and casts (`int` / `float` / `string` / `bool` / `json`); no expression language, no code.
- **`connect.condition`** — evaluates `rules` (`eq neq gt gte lt lte in not_in contains starts_with ends_with exists not_exists empty not_empty`, `match` all/any) and takes one branch through core's `NodeResult::branch()`; the other branch is skipped, not run. No regex operator by design.
- **`connect.delay`** — waits `seconds` or `until` an ISO-8601 time using core's engine-resumed timers: a queued run pauses on a persisted timer with no worker sleeping; a synchronous run sleeps inline only up to core's cap. `delay.max_seconds` bounds the wait (default 30 days).
- **`connect.batch`** — splits a list into fixed-size batches (`batch.max_size`, default 1000).
- New `@api` exceptions: `HttpNodeException` (base), `InvalidHttpConnectionException`, `EgressDeniedException`, `HttpRequestFailedException` and `MappingException`; the `Nodes\*` classes are `@api`. `WebhookVerificationException` stays `@internal`.

### Changed

- Requires `padosoft/laravel-flow ^2.6` (was `^2.0`) and declares `psr/http-message`.

### Notes

- The condition node needs core's `flow_run_nodes.active_ports` migration and the delay node its `resume_at` migration (both published with `--tag=laravel-flow-migrations`); schedule `flow:resume-due-timers` every minute for delays.
- Nothing in v1.0 changed: the triggers, their config and the webhook wire format are untouched.

## [1.0.0] — 2026-09-26

First stable release: declarative trigger sources for [`padosoft/laravel-flow`](https://github.com/padosoft/laravel-flow) (requires core `^2.0`).

### Added

- **Schedule trigger**: `schedule_triggers` entries (`flow`, `cron`, `input`, optional IANA `timezone`) are registered on Laravel's own scheduler and dispatch the flow with the static input. Malformed entries are skipped and logged at boot. Run-time `fire()` failures are logged and never abort the rest of the schedule. The scheduler is resolved lazily.
- **Event trigger**: `event_triggers` entries (`event`, `flow`, optional `mapper`) listen for a host event and dispatch the flow with the input built by an `EventInputMapper`. A throwing mapper creates no run, and no exception ever escapes into the host's event-dispatch call stack.
- **Inbound signed webhook trigger** (opt-in): one `POST {route_prefix}/{slug}` route per entry. It verifies `X-Laravel-Flow-Signature: t=…,v1=…` (HMAC-SHA256 over `timestamp.body`, the same scheme as core's outbound webhooks) with a timestamp window and atomic cache-backed replay protection. Responses are `202`, `401`, `404`, `422` and a generic `500`. Secrets stay out of `route:cache`.
- `Contracts\EventInputMapper` and `Contracts\WebhookInputMapper` (`@api`). All triggers implement core's `Padosoft\LaravelFlow\Contracts\FlowTrigger`.
- CI on PHP 8.3 / 8.4 / 8.5 × Laravel 13: Pint, PHPStan level 8, PHPUnit Unit + Contract suites.

### Changed

- Core dependency moved from the `dev-task/v2d-realtime-triggers` development branch (via a local path repository) to the tagged Packagist release `padosoft/laravel-flow: ^2.0`. The path repository, the `minimum-stability: dev` override and CI's sibling checkout of core are removed, so a plain `composer require padosoft/laravel-flow-connect` now works.

## [0.0.1] — 2026-07-07

- Pre-alpha scaffold for Packagist registration.

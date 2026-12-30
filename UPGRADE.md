# Upgrade guide

## 2.1 → 2.2

2.2 requires [`padosoft/laravel-flow`](https://github.com/padosoft/laravel-flow) `^3.2`.

Owned store (`persistence.mode` omitted or `owned`): no action. Trigger config, webhook wire format and node types are unchanged. `TriggerDispatcher` and `ScheduledTriggerRunner` accept optional trailing constructor arguments with a `null` default. `config['context']` on a binding is ignored. Cache dedup keys stay the 2.1 shape. A reused idempotency key is reported as `duplicate` when core returns the existing run. `connect.http.request` declares external effects; owned mode ignores that marker.

The tenant is never taken from a webhook payload, a header or an event object.

Embedded mode (`persistence.mode = embedded`):

- Publish and run `laravel-flow-embedded-migrations`.
- Bind `ExecutionContextResolver` so `restore()` enters the tenant before any query and sets core's `TenantStamp`.
- Put `context` on cron, event and webhook trigger entries that start a run outside a tenant request. After signature verification, webhook and event mappers run inside that restored tenant. An explicit embedded `context` needs one tenant string; `tenant`, `org_id` and the configured tenant key must agree.
- Put `config['context']` on each schedule `TriggerBinding`. A binding without it is `failed`.
- If `embedded.system_connection` is set, bind `Contracts\SystemTriggerRepository`. The runner fails otherwise.
- Row security is detected on the Flow tables, as in core. A host store with its own tables sets `laravel-flow-connect.embedded.row_security` to `true`.
- Cache dedup keys include the tenant only in embedded mode.
- Keep `flow:resume-due-timers` scheduled: core 3.2 already resumes delay nodes through `SystemRunLookup` and `system_connection`.

## 1.x → 2.0

2.0 adds database-driven triggers and moves to the Laravel Flow 3.0 platform. There are no compatibility shims.

### Platform

- **PHP `^8.5`** (was `^8.3`).
- **`padosoft/laravel-flow` `^3.0`** (was `^2.6`). Publish and run the core's new migrations (`php artisan vendor:publish --tag=laravel-flow-migrations && php artisan migrate`): 3.0 adds `flow_runs.metadata`, `execution_context`, `queue`, `root_run_id` and the other columns the dispatcher relies on. Read the core's `docs/UPGRADE.md` (section v2.x → v3.0) for its breaking changes.
- `minimum-stability` is `stable`.

### Unchanged

The schedule, event and webhook triggers, their config keys, the webhook wire format and the five `connect.*` nodes behave as in 1.1.

### New: DB-driven triggers

Nothing changes until you use `TriggerDispatcher`. To adopt it, bind your own implementations in a service provider (a host binding always wins over the package defaults):

| Contract | Bind your… | Package default |
|---|---|---|
| `Contracts\TriggerRepository` | rules from your database | bindings from `laravel-flow-connect.bindings` |
| `Contracts\TriggerGate` | scope / limits / quick conditions (must not consume what it cannot give back) | allows everything |
| `Contracts\DedupStore` | atomic claim per binding and dedup key (unique index), where quotas are consumed; `release()` gives them back | `Cache::add()` on `dedup.store` |

If your core `ExecutionContextResolver` is tenant-aware (`laravel-flow.context_resolver`), deferred bindings are re-evaluated in the tenant that dispatched them.

### New config keys

Re-publish the config or add by hand:

```php
'bindings' => [],
'dedup' => ['store' => env('LARAVEL_FLOW_CONNECT_DEDUP_STORE'), 'ttl_seconds' => 86400],
'dispatch' => ['max_chain_depth' => 3, 'max_defers' => 3, 'queue' => env('LARAVEL_FLOW_CONNECT_DISPATCH_QUEUE')],
'rate_limiter' => ['store' => env('LARAVEL_FLOW_CONNECT_RATE_LIMITER_STORE', 'redis')],
```

Use shared cache stores (redis, database) for `dedup.store` and `rate_limiter.store` in production: the array store only works inside one process.

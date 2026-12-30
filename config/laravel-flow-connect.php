<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Schedule triggers
    |--------------------------------------------------------------------------
    |
    | Each entry starts a flow run on a cron schedule. `flow` is the target
    | flow's registered name, `cron` a standard 5-field cron expression,
    | `input` the static input array handed to the flow (already shaped for
    | its declared input — the trigger does not transform it further), and
    | `timezone` an optional IANA timezone string (defaults to the
    | application's own `config('app.timezone')` when omitted).
    |
    | An entry with a malformed `flow`/`cron` is SKIPPED (not registered) and
    | logged as a warning at boot — one bad entry never prevents the rest of
    | the schedule, or the host application's console kernel, from booting.
    |
    | Example:
    |
    | 'schedule_triggers' => [
    |     ['flow' => 'daily-report', 'cron' => '0 6 * * *', 'input' => ['range' => 'yesterday']],
    |     ['flow' => 'acme-digest', 'cron' => '0 8 * * *', 'context' => ['tenant' => 'acme']],
    | ],
    |
    */

    'schedule_triggers' => [],

    /*
    |--------------------------------------------------------------------------
    | Event triggers
    |--------------------------------------------------------------------------
    |
    | Each entry starts a flow run when a host application event fires.
    | `event` is the event's fully-qualified class-string, `flow` the target
    | flow's registered name, and `mapper` an OPTIONAL fully-qualified
    | class-string implementing
    | \Padosoft\LaravelFlowConnect\Contracts\EventInputMapper, container-
    | resolved and invoked per firing to build the flow's input from the
    | event object. Omitting `mapper` fires the flow with an empty input
    | array (no mapping performed).
    |
    | An entry with a malformed `event`/`flow`/`mapper` is SKIPPED (not
    | registered) and logged as a warning at boot — one bad entry never
    | prevents the rest of the registrations, or the host application's
    | boot, from completing. A mapper that THROWS at run time is caught and
    | logged the same way: the listener never lets an exception escape into
    | the host application's own event-dispatch call stack, and no flow run
    | is created for that occurrence.
    |
    | Example:
    |
    | 'event_triggers' => [
    |     ['event' => \App\Events\OrderPlaced::class, 'flow' => 'fulfill-order', 'mapper' => \App\Flow\OrderPlacedMapper::class],
    | ],
    |
    */

    'event_triggers' => [],

    /*
    |--------------------------------------------------------------------------
    | Inbound webhook triggers
    |--------------------------------------------------------------------------
    |
    | Opt-in (disabled by default): when `enabled` is true, one POST route is
    | registered per entry in `triggers`, at `{route_prefix}/{array key}`.
    | Each request must carry an
    | `X-Laravel-Flow-Signature: t={unix timestamp},v1={hex hmac-sha256}`
    | header — the SAME scheme core's own outbound webhook delivery uses
    | (`Padosoft\LaravelFlow\WebhookDeliveryClient`) — computed over
    | "{timestamp}.{raw body}" keyed by the entry's `secret`. A request whose
    | signature is missing/invalid, whose timestamp falls outside
    | `replay_window_seconds`, or whose signature has already been consumed
    | within that window (replay) is rejected with 401 and never reaches the
    | target flow. `flow` is the target flow's registered name; `mapper` an
    | OPTIONAL fully-qualified class-string implementing
    | \Padosoft\LaravelFlowConnect\Contracts\WebhookInputMapper — omitting it
    | fires the flow with the decoded JSON payload verbatim as input.
    |
    | An entry with a malformed key/`flow`/`secret`/`mapper` is SKIPPED (not
    | routed) and logged as a warning at boot. A mapper that THROWS at
    | request time, or a `fire()` failure, is logged with full detail (to
    | this application's own log) but answered to the EXTERNAL caller with a
    | generic error — the failure detail never appears in the HTTP response.
    |
    | Example:
    |
    | 'webhook' => [
    |     'enabled' => true,
    |     'triggers' => [
    |         'order-webhook' => ['flow' => 'fulfill-order', 'secret' => env('ORDER_WEBHOOK_SECRET'), 'mapper' => \App\Flow\OrderWebhookMapper::class, 'context' => ['tenant' => 'acme']],
    |     ],
    | ],
    |
    */

    'webhook' => [
        'enabled' => env('LARAVEL_FLOW_CONNECT_WEBHOOK_ENABLED', false),
        'route_prefix' => env('LARAVEL_FLOW_CONNECT_WEBHOOK_ROUTE_PREFIX', 'laravel-flow-connect/webhook'),
        'replay_window_seconds' => env('LARAVEL_FLOW_CONNECT_WEBHOOK_REPLAY_WINDOW_SECONDS', 300),
        'triggers' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP node (`connect.http.request`)
    |--------------------------------------------------------------------------
    |
    | A graph names a CONNECTION; it never carries a credential. Base URL, auth,
    | timeouts and limits live here, so a stored graph, a run row or a dashboard
    | cannot leak a secret. Read the secret from the environment:
    |
    | 'connections' => [
    |     'stripe' => [
    |         'base_url' => 'https://api.stripe.com/v1',
    |         'auth' => ['type' => 'bearer', 'token' => env('STRIPE_SECRET')],
    |         // auth types: none | bearer {token} | basic {username, password}
    |         //             | header {header, value}
    |         'headers' => ['Accept' => 'application/json'],   // sent on every request
    |         'timeout' => 30,                    // seconds
    |         'connect_timeout' => 5,
    |         'verify' => true,                   // TLS certificate verification
    |         'max_response_bytes' => 1048576,    // larger responses fail the node
    |         'idempotency_header' => 'Idempotency-Key', // optional; one stable key per node
    |         'allow_private_network' => false,   // true only for an internal service
    |     ],
    | ],
    |
    | `allowed_hosts` is the egress allow-list: a request goes out only when its
    | host EQUALS the connection's host AND is listed here (exact, or
    | `*.example.com` for subdomains). EMPTY MEANS DENY ALL, so the node is inert
    | until a host opts in. Unless a connection sets `allow_private_network`,
    | hosts that resolve to loopback, private, link-local (cloud metadata), CGNAT
    | or reserved addresses are refused, and redirects are never followed.
    |
    | A malformed connection fails only the node that uses it, never boot.
    |
    */

    'http' => [
        'allowed_hosts' => [],
        'connections' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Delay node (`connect.delay`)
    |--------------------------------------------------------------------------
    |
    | `max_seconds` is the longest a delay may wait (default 30 days), so a typo
    | cannot park a run for years. The node needs core's `resume_at` migration,
    | QUEUED runs (a synchronous run only sleeps up to core's
    | `laravel-flow.executor.max_inline_delay_seconds`), and this scheduled every
    | minute as the safety net for a lost job or a queue driver that cannot delay:
    |
    |     Schedule::command('flow:resume-due-timers')->everyMinute()->withoutOverlapping();
    |
    */

    'delay' => [
        'max_seconds' => 2_592_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Batch node (`connect.batch`)
    |--------------------------------------------------------------------------
    |
    | `max_size` caps a batch's size (default 1000), so a bad `size` cannot turn
    | a list into one giant batch by accident.
    |
    */

    'batch' => [
        'max_size' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | DB-driven trigger bindings (TriggerDispatcher)
    |--------------------------------------------------------------------------
    |
    | A host normally binds its own Contracts\TriggerRepository (rules from
    | its database), Contracts\TriggerGate and Contracts\DedupStore. Without
    | them the package falls back to: bindings from this array, a gate that
    | allows everything and a cache-based dedup store.
    |
    | 'bindings' => [
    |     'order.placed' => [
    |         ['id' => 'rule-1', 'definition' => 'fulfill-order', 'version' => null,
    |          'config' => ['queue' => 'flows'], 'metadata' => ['rule_id' => 1]],
    |     ],
    | ],
    |
    | `definition` is a definition NAME (string) or the id of one of its rows
    | (int); `version` null = latest published.
    |
    */

    'bindings' => [],

    'dedup' => [
        // null = the default cache store; use a shared one (redis, database) in production.
        'store' => env('LARAVEL_FLOW_CONNECT_DEDUP_STORE'),
        'ttl_seconds' => env('LARAVEL_FLOW_CONNECT_DEDUP_TTL_SECONDS', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | TriggerDispatcher
    |--------------------------------------------------------------------------
    |
    | `max_chain_depth`: an event whose chain already holds this many bindings
    | starts nothing more (reason `cycle`), on top of the per-binding check.
    | `max_defers`: how many times a gate may answer `defer` for one binding
    | and one event before it is skipped (reason `defer_limit`).
    | `queue`: queue of the started runs and of the deferral jobs when the
    | binding does not set `config['queue']` (null = the core's default).
    |
    */

    'dispatch' => [
        'max_chain_depth' => 3,
        'max_defers' => 3,
        'queue' => env('LARAVEL_FLOW_CONNECT_DISPATCH_QUEUE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scoped rate limiter (Support\ScopedRateLimiter)
    |--------------------------------------------------------------------------
    |
    | Cache store of the per-scope counters. It must be shared by every worker
    | (redis, database): the array store only limits inside one process.
    |
    */

    'rate_limiter' => [
        'store' => env('LARAVEL_FLOW_CONNECT_RATE_LIMITER_STORE', 'redis'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Embedded schedule sweep
    |--------------------------------------------------------------------------
    |
    | Core detects PostgreSQL row security on `flow_runs` / `flow_run_nodes`.
    | A host store that keeps schedule bindings on its own tables can set
    | `row_security` to true so `flow-connect:run-schedules` still requires
    | `laravel-flow.embedded.system_connection` and a SystemTriggerRepository.
    |
    */

    'embedded' => [
        'row_security' => env('LARAVEL_FLOW_CONNECT_ROW_SECURITY', false),
    ],

];

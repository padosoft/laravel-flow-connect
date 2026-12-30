<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Embedded;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;
use Padosoft\LaravelFlow\Executor\GraphRunner;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\Contracts\SystemTriggerRepository;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\Nodes\HttpRequestNode;
use Padosoft\LaravelFlowConnect\Schedule\ScheduledTriggerRunner;
use Padosoft\LaravelFlowConnect\Support\CacheDedupStore;
use Padosoft\LaravelFlowConnect\Support\TriggerContext;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Nodes\EchoNode;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Steps\EchoStep;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\EmbeddedContextResolver;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\InMemorySystemTriggerRepository;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\InMemoryTriggerRepository;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\LeakyStampResolver;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\ScriptedTriggerGate;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;
use Padosoft\LaravelFlowConnect\Triggers\ScheduleTriggerRegistrar;
use Padosoft\LaravelFlowConnect\Triggers\TriggerTypes;
use Padosoft\LaravelFlowConnect\Triggers\WebhookTrigger;

/**
 * laravel-flow 3.2 embedded mode: tenant-scoped starts, per-tenant
 * idempotency, HTTP calls outside the store transaction, and the system
 * schedule listing.
 */
final class EmbeddedCompatibilityTest extends TestCase
{
    private InMemoryTriggerRepository $repository;

    private InMemorySystemTriggerRepository $system;

    protected function getPackageProviders($app): array
    {
        return [LaravelFlowServiceProvider::class, LaravelFlowConnectServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.mode', 'embedded');
        $app['config']->set('laravel-flow.persistence.tenant_key', 'org_id');
        $app['config']->set('laravel-flow.context_resolver', EmbeddedContextResolver::class);
        $app['config']->set('laravel-flow.nodes.handlers', [EchoNode::class]);
        $app['config']->set('laravel-flow-connect.http', [
            'allowed_hosts' => ['93.184.216.34'],
            'connections' => ['api' => ['base_url' => 'https://93.184.216.34/v1']],
        ]);
        $app['config']->set('laravel-flow-connect.webhook', [
            'enabled' => true,
            'triggers' => [
                'acme-hook' => [
                    'flow' => 'automazione-1',
                    'secret' => 'webhook-secret',
                    'context' => ['tenant' => 'acme'],
                ],
            ],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 3).'/vendor/padosoft/laravel-flow/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();
        EmbeddedContextResolver::$tenant = null;

        $this->repository = new InMemoryTriggerRepository;
        $this->system = new InMemorySystemTriggerRepository;
        $this->app->instance(TriggerRepository::class, $this->repository);
        $this->app->instance(SystemTriggerRepository::class, $this->system);
        $this->app->instance(TriggerGate::class, new ScriptedTriggerGate);
        $this->app->instance(DedupStore::class, new CacheDedupStore(
            $this->app->make('cache'),
            'array',
            60,
            $this->app->make(EmbeddedContextResolver::class),
        ));

        $this->publish('automazione-1');
        $this->publishHttpFlow();
        $this->registerLegacy('automazione-1');
    }

    protected function tearDown(): void
    {
        EmbeddedContextResolver::$tenant = null;

        // The embedded idempotency migration restores a global unique on
        // rollback; two tenants that reused a key would make that down() fail.
        if (isset($this->app)) {
            FlowRunRecord::query()->delete();
        }

        parent::tearDown();
    }

    public function test_http_request_node_declares_external_effects(): void
    {
        $this->assertTrue(is_a(HttpRequestNode::class, DeclaresExternalEffects::class, true));
    }

    public function test_http_call_runs_with_no_open_store_transaction(): void
    {
        $this->enter('acme');
        Http::preventStrayRequests();
        $levelDuringCall = null;
        Http::fake(function () use (&$levelDuringCall) {
            $levelDuringCall = DB::connection()->transactionLevel();

            return Factory::response(['id' => 1], 200, ['Content-Type' => 'application/json']);
        });

        $result = $this->app->make(GraphRunner::class)->run(
            new GraphDefinition([new GraphNode('call', 'connect.http.request', ['connection' => 'api', 'path' => 'orders'])], []),
            [],
        );

        $this->assertSame(NodeState::Succeeded, $result->nodeStates['call']);
        $this->assertSame(0, $levelDuringCall);
        Http::assertSentCount(1);
    }

    public function test_schedule_trigger_starts_the_run_in_the_configured_tenant(): void
    {
        $schedule = new Schedule($this->app);
        $this->app->make(ScheduleTriggerRegistrar::class)->register($schedule, [
            ['flow' => 'automazione-1', 'cron' => '* * * * *', 'context' => ['tenant' => 'acme']],
        ]);

        $schedule->events()[0]->run($this->app);

        $run = FlowRunRecord::query()->sole();
        $this->assertSame('acme', $run->org_id);
        $this->assertNull(EmbeddedContextResolver::$tenant);
    }

    public function test_webhook_starts_the_run_in_the_configured_tenant(): void
    {
        $body = '{"order_id":42}';
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'webhook-secret');

        $this->call('POST', 'laravel-flow-connect/webhook/acme-hook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LARAVEL_FLOW_SIGNATURE' => sprintf('t=%d,v1=%s', $timestamp, $signature),
        ], $body)->assertStatus(202);

        $run = FlowRunRecord::query()->sole();
        $this->assertSame('acme', $run->org_id);
    }

    public function test_webhook_payload_tenant_is_ignored(): void
    {
        $body = '{"order_id":42,"tenant":"globex","context":{"tenant":"globex"}}';
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'webhook-secret');

        $this->call('POST', 'laravel-flow-connect/webhook/acme-hook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LARAVEL_FLOW_SIGNATURE' => sprintf('t=%d,v1=%s', $timestamp, $signature),
        ], $body)->assertStatus(202);

        $run = FlowRunRecord::query()->sole();
        $this->assertSame('acme', $run->org_id);
        $this->assertSame(42, $run->input['order_id'] ?? null);
        $this->assertSame('globex', $run->input['tenant'] ?? null);
    }

    public function test_stamp_returns_to_the_previous_tenant_when_the_resolver_does_not_clear_it(): void
    {
        $this->app->instance(ExecutionContextResolver::class, new LeakyStampResolver);

        $stamp = $this->app->make(TenantStamp::class);
        $this->assertInstanceOf(ArrayTenantStamp::class, $stamp);
        $stamp->setTenantId('acme');
        LeakyStampResolver::$tenant = 'acme';

        $seen = null;
        $this->app->make(TriggerContext::class)->run(
            ['tenant' => 'globex'],
            function () use ($stamp, &$seen): void {
                $seen = $stamp->tenantId();
            },
        );

        $this->assertSame('globex', $seen);
        $this->assertSame('acme', $stamp->tenantId());
        LeakyStampResolver::$tenant = null;
    }

    public function test_numeric_tenant_string_is_preserved(): void
    {
        $stamp = $this->app->make(TenantStamp::class);
        $this->assertInstanceOf(ArrayTenantStamp::class, $stamp);

        $seen = null;
        $this->app->make(TriggerContext::class)->run(
            ['tenant' => '123'],
            function () use ($stamp, &$seen): void {
                $seen = $stamp->tenantId();
            },
        );

        $this->assertSame('123', $seen);
        $this->assertIsString($seen);
    }

    public function test_embedded_schedule_binding_without_context_fails(): void
    {
        $this->system->add(TriggerTypes::SCHEDULE, new TriggerBinding('orario-1', 'automazione-1', null, [
            'calendar' => ['frequency' => 'daily', 'time' => '08:30', 'timezone' => 'UTC'],
        ]));

        $report = $this->app->make(ScheduledTriggerRunner::class)->run(
            new DateTimeImmutable('2026-01-14 08:31', new DateTimeZone('UTC')),
        );

        $this->assertSame(['bindingId' => 'orario-1', 'outcome' => 'failed', 'reason' => 'missing_context'], $report->for('orario-1'));
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_invalid_binding_context_fails_only_that_binding(): void
    {
        $this->system->add(TriggerTypes::SCHEDULE, new TriggerBinding('bad', 'automazione-1', null, [
            'calendar' => ['frequency' => 'daily', 'time' => '08:30', 'timezone' => 'UTC'],
            'context' => ['tenant' => 'acme', 'org_id' => 'globex'],
        ]));
        $this->system->add(TriggerTypes::SCHEDULE, new TriggerBinding('good', 'automazione-1', null, [
            'calendar' => ['frequency' => 'daily', 'time' => '08:30', 'timezone' => 'UTC'],
            'context' => ['tenant' => 'acme'],
        ]));

        $report = $this->app->make(ScheduledTriggerRunner::class)->run(
            new DateTimeImmutable('2026-01-14 08:31', new DateTimeZone('UTC')),
        );

        $this->assertSame('failed', $report->for('bad')['outcome'] ?? null);
        $this->assertSame('dispatched', $report->for('good')['outcome'] ?? null);
        $this->assertSame(1, FlowRunRecord::query()->count());
    }

    public function test_same_idempotency_key_starts_one_run_per_tenant(): void
    {
        $bindingAcme = new TriggerBinding('shared-rule', 'automazione-1', null, [
            'calendar' => ['frequency' => 'daily', 'time' => '08:30', 'timezone' => 'UTC'],
            'context' => ['tenant' => 'acme'],
        ]);
        $bindingGlobex = new TriggerBinding('shared-rule', 'automazione-1', null, [
            'calendar' => ['frequency' => 'daily', 'time' => '08:30', 'timezone' => 'UTC'],
            'context' => ['tenant' => 'globex'],
        ]);
        $this->system->add(TriggerTypes::SCHEDULE, $bindingAcme);
        $this->system->add(TriggerTypes::SCHEDULE, $bindingGlobex);

        $now = new DateTimeImmutable('2026-01-14 08:31', new DateTimeZone('UTC'));
        $first = $this->app->make(ScheduledTriggerRunner::class)->run($now);
        $second = $this->app->make(ScheduledTriggerRunner::class)->run($now);

        $this->assertSame(2, $first->count('dispatched'));
        $this->assertSame(2, $second->count('duplicate'));
        $this->assertGreaterThan(0, $this->system->calls);

        $stamp = $this->app->make(TenantStamp::class);
        $this->assertInstanceOf(ArrayTenantStamp::class, $stamp);

        $stamp->setTenantId('acme');
        $this->assertSame(1, FlowRunRecord::query()->where('org_id', 'acme')->count());
        $acme = FlowRunRecord::query()->where('org_id', 'acme')->sole();

        $stamp->setTenantId('globex');
        $globex = FlowRunRecord::query()->where('org_id', 'globex')->sole();

        $this->assertSame($acme->idempotency_key, $globex->idempotency_key);
        $this->assertNotSame($acme->id, $globex->id);
        $this->assertSame(2, FlowRunRecord::query()->count());
    }

    public function test_cache_dedup_is_scoped_per_tenant(): void
    {
        $store = new CacheDedupStore($this->app->make('cache'), 'array', 60, $this->app->make(EmbeddedContextResolver::class));
        $binding = new TriggerBinding('shared-rule', 'automazione-1', null, []);
        $event = new TriggerEvent('orario', [], 'orario:shared-rule:2026-01-14T08:30');

        $this->enter('acme');
        $this->assertIsString($store->claim($binding, $event));
        $this->assertNull($store->claim($binding, $event));

        $this->enter('globex');
        $this->assertIsString($store->claim($binding, $event));
    }

    public function test_resume_due_timers_uses_system_lookup_in_embedded_mode(): void
    {
        $this->enter('acme');
        $this->publishDelayFlow();

        $this->app->make(FlowEngine::class)->dispatchDefinition('delay-flow', null, []);

        $this->travel(10)->seconds();
        EmbeddedContextResolver::$tenant = null;
        $stamp = $this->app->make(TenantStamp::class);
        if ($stamp instanceof ArrayTenantStamp) {
            $stamp->setTenantId(null);
        }

        $this->artisan('flow:resume-due-timers', ['--sync' => true])->assertSuccessful();

        $this->assertSame('succeeded', FlowRunRecord::query()->where('definition_name', 'delay-flow')->sole()->status);
    }

    public function test_webhook_trigger_class_still_dispatches(): void
    {
        $this->enter('acme');
        $this->app->make(WebhookTrigger::class)->fire('automazione-1', ['order_id' => 1]);

        $this->assertSame('acme', FlowRunRecord::query()->sole()->org_id);
    }

    private function enter(string $tenant): void
    {
        EmbeddedContextResolver::$tenant = $tenant;
        $stamp = $this->app->make(TenantStamp::class);

        if ($stamp instanceof ArrayTenantStamp) {
            $stamp->setTenantId($tenant);
        }
    }

    private function publish(string $name): void
    {
        $definitions = $this->app->make(DefinitionRepository::class);
        $draft = $definitions->createDraft($name, new GraphDefinition([new GraphNode('a', 'test.echo', ['in' => ['def' => $name]])], []));
        $definitions->publish($name, $draft->version);
    }

    private function publishHttpFlow(): void
    {
        $definitions = $this->app->make(DefinitionRepository::class);
        $draft = $definitions->createDraft('http-flow', new GraphDefinition([
            new GraphNode('call', 'connect.http.request', ['connection' => 'api']),
        ], []));
        $definitions->publish('http-flow', $draft->version);
    }

    private function publishDelayFlow(): void
    {
        $definitions = $this->app->make(DefinitionRepository::class);
        $draft = $definitions->createDraft('delay-flow', new GraphDefinition([
            new GraphNode('wait', 'connect.delay', ['seconds' => 1, 'in' => ['ok' => true]]),
        ], []));
        $definitions->publish('delay-flow', $draft->version);
    }

    private function registerLegacy(string $name): void
    {
        $this->app->make(FlowEngine::class)
            ->define($name)
            ->step('echo', EchoStep::class)
            ->register();
    }
}

<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Embedded;

use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Events\OrderPlaced;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Mappers\TenantRecordingEventMapper;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Mappers\TenantRecordingWebhookMapper;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Nodes\EchoNode;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Steps\EchoStep;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\EmbeddedContextResolver;

final class MapperTenantOrderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaravelFlowServiceProvider::class, LaravelFlowConnectServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.mode', 'embedded');
        $app['config']->set('laravel-flow.context_resolver', EmbeddedContextResolver::class);
        $app['config']->set('laravel-flow.nodes.handlers', [EchoNode::class]);
        $app['config']->set('laravel-flow-connect.webhook', [
            'enabled' => true,
            'triggers' => [
                'mapped-hook' => [
                    'flow' => 'automazione-1',
                    'secret' => 'webhook-secret',
                    'mapper' => TenantRecordingWebhookMapper::class,
                    'context' => ['tenant' => 'acme'],
                ],
            ],
        ]);
        $app['config']->set('laravel-flow-connect.event_triggers', [
            ['event' => OrderPlaced::class, 'flow' => 'automazione-1', 'mapper' => TenantRecordingEventMapper::class, 'context' => ['tenant' => 'acme']],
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
        TenantRecordingWebhookMapper::$tenantAtMap = null;
        TenantRecordingEventMapper::$tenantAtMap = null;

        $definitions = $this->app->make(DefinitionRepository::class);
        $draft = $definitions->createDraft('automazione-1', new GraphDefinition([new GraphNode('a', 'test.echo', ['in' => ['def' => 'x']])], []));
        $definitions->publish('automazione-1', $draft->version);
        $this->app->make(FlowEngine::class)->define('automazione-1')->step('echo', EchoStep::class)->register();
    }

    protected function tearDown(): void
    {
        EmbeddedContextResolver::$tenant = null;
        if (isset($this->app)) {
            FlowRunRecord::query()->delete();
        }
        parent::tearDown();
    }

    public function test_webhook_mapper_runs_inside_the_configured_tenant(): void
    {
        $body = '{"order_id":7,"tenant":"globex"}';
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'webhook-secret');

        $this->call('POST', 'laravel-flow-connect/webhook/mapped-hook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LARAVEL_FLOW_SIGNATURE' => sprintf('t=%d,v1=%s', $timestamp, $signature),
        ], $body)->assertStatus(202);

        $this->assertSame('acme', TenantRecordingWebhookMapper::$tenantAtMap);
        $this->assertSame('acme', FlowRunRecord::query()->sole()->org_id);
    }

    public function test_event_mapper_runs_inside_the_configured_tenant(): void
    {
        event(new OrderPlaced(9));

        $this->assertSame('acme', TenantRecordingEventMapper::$tenantAtMap);
        $this->assertSame('acme', FlowRunRecord::query()->sole()->org_id);
    }
}

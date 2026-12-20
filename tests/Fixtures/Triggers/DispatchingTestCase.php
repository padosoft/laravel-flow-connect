<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Nodes\EchoNode;
use Padosoft\LaravelFlowConnect\TriggerBinding;

/**
 * Real core on sqlite with persisted definitions and in-memory host contracts.
 */
abstract class DispatchingTestCase extends TestCase
{
    protected InMemoryTriggerRepository $repository;

    protected ScriptedTriggerGate $gate;

    protected InMemoryDedupStore $dedup;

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
        $app['config']->set('laravel-flow.context_resolver', RecordingContextResolver::class);
        $app['config']->set('laravel-flow.nodes.handlers', [EchoNode::class]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 3).'/vendor/padosoft/laravel-flow/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();
        RecordingContextResolver::$tenant = null;

        $this->repository = new InMemoryTriggerRepository;
        $this->gate = new ScriptedTriggerGate;
        $this->dedup = new InMemoryDedupStore;
        $this->app->instance(TriggerRepository::class, $this->repository);
        $this->app->instance(TriggerGate::class, $this->gate);
        $this->app->instance(DedupStore::class, $this->dedup);

        $this->publish('automazione-1');
        $this->publish('automazione-2');
    }

    protected function tearDown(): void
    {
        RecordingContextResolver::$tenant = null;
        parent::tearDown();
    }

    protected function publish(string $name): void
    {
        $definitions = $this->app->make(DefinitionRepository::class);
        $draft = $definitions->createDraft($name, new GraphDefinition([new GraphNode('a', 'test.echo', ['in' => ['def' => $name]])], []));
        $definitions->publish($name, $draft->version);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, scalar|array<mixed>|null>  $metadata
     */
    protected function bind(string $type, string $id, string $definition, array $config = [], array $metadata = []): TriggerBinding
    {
        $binding = new TriggerBinding($id, $definition, null, $config, $metadata);
        $this->repository->add($type, $binding);

        return $binding;
    }
}

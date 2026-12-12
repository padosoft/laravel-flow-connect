<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\Graph\Exceptions\DefinitionNotFoundException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\DispatchReport;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\Jobs\DeferredBindingJob;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Nodes\EchoNode;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\InMemoryDedupStore;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\InMemoryTriggerRepository;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\LateRunRepository;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\RecordingContextResolver;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\ScriptedTriggerGate;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerDispatcher;
use Padosoft\LaravelFlowConnect\TriggerEvent;
use RuntimeException;

/**
 * TriggerDispatcher end to end on the real core: persisted definitions,
 * real runs on the sync queue, host contracts replaced by in-memory fakes.
 */
final class TriggerDispatcherTest extends TestCase
{
    private const TYPE = 'richiesta.creata';

    private InMemoryTriggerRepository $repository;

    private ScriptedTriggerGate $gate;

    private InMemoryDedupStore $dedup;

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
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/vendor/padosoft/laravel-flow/database/migrations');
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

    private function publish(string $name): void
    {
        $definitions = $this->app->make(DefinitionRepository::class);
        $draft = $definitions->createDraft($name, new GraphDefinition([new GraphNode('a', 'test.echo', ['in' => ['def' => $name]])], []));
        $definitions->publish($name, $draft->version);
    }

    private function dispatcher(): TriggerDispatcher
    {
        return $this->app->make(TriggerDispatcher::class);
    }

    /**
     * @param  list<string>  $chain
     */
    private function event(string $dedupKey = 'richiesta:10', array $chain = []): TriggerEvent
    {
        return new TriggerEvent(self::TYPE, ['richiesta_id' => 10], $dedupKey, ['azienda_id' => 3], $chain);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function bind(string $id, string $definition, array $config = [], array $metadata = []): TriggerBinding
    {
        $binding = new TriggerBinding($id, $definition, null, $config, $metadata);
        $this->repository->add(self::TYPE, $binding);

        return $binding;
    }

    public function test_dispatches_each_allowed_binding_once(): void
    {
        $this->bind('regola-1', 'automazione-1', [], ['automazione_id' => 1]);
        $this->bind('regola-2', 'automazione-2', ['queue' => 'automazioni']);

        $report = $this->dispatcher()->dispatch($this->event());

        $this->assertSame(2, $report->count(DispatchReport::DISPATCHED));
        $this->assertCount(2, $report->runIds());

        $first = FlowRunRecord::query()->findOrFail($report->runIds()[0]);
        $this->assertSame('automazione-1', $first->definition_name);
        $this->assertSame(['richiesta_id' => 10], $first->input);
        $this->assertSame([
            'automazione_id' => 1,
            'binding_id' => 'regola-1',
            'dedup_key' => 'richiesta:10',
            'chain' => ['regola-1'],
        ], $first->metadata);
        $this->assertSame(hash('sha256', 'regola-1|richiesta:10'), $first->idempotency_key);
        $this->assertNull($first->queue);

        $second = FlowRunRecord::query()->findOrFail($report->runIds()[1]);
        $this->assertSame('regola-2', $second->metadata['binding_id'] ?? null);
        $this->assertSame('automazioni', $second->queue);
    }

    public function test_trigger_metadata_cannot_be_forged_by_the_binding(): void
    {
        $this->bind('regola-1', 'automazione-1', [], ['chain' => [], 'binding_id' => 'altro']);

        $report = $this->dispatcher()->dispatch($this->event());

        $run = FlowRunRecord::query()->findOrFail($report->runIds()[0]);
        $this->assertSame('regola-1', $run->metadata['binding_id'] ?? null);
        $this->assertSame(['regola-1'], $run->metadata['chain'] ?? null);
    }

    public function test_configured_default_queue_applies_when_binding_has_none(): void
    {
        $this->app['config']->set('laravel-flow-connect.dispatch.queue', 'flows');
        $this->bind('regola-1', 'automazione-1');

        $report = $this->dispatcher()->dispatch($this->event());

        $this->assertSame('flows', FlowRunRecord::query()->findOrFail($report->runIds()[0])->queue);
    }

    public function test_skip_and_defer_are_reported(): void
    {
        Queue::fake();
        $this->bind('regola-1', 'automazione-1');
        $this->bind('regola-2', 'automazione-2', ['queue' => 'automazioni']);
        $this->gate->script('regola-1', GateDecision::skip('fuori_ambito'));
        $this->gate->script('regola-2', GateDecision::defer(30));

        $report = $this->dispatcher()->dispatch($this->event());

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'skipped', 'reason' => 'fuori_ambito'], $report->for('regola-1'));
        $this->assertSame(['bindingId' => 'regola-2', 'outcome' => 'deferred'], $report->for('regola-2'));
        $this->assertSame([], $report->runIds());
        $this->assertSame([], $this->dedup->claims);
        Queue::assertPushed(DeferredBindingJob::class, fn (DeferredBindingJob $job): bool => $job->delay === 30
            && $job->bindingId === 'regola-2'
            && $job->attempt === 1
            && $job->queue === 'automazioni');
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_duplicate_dedup_key_is_not_dispatched_twice(): void
    {
        $this->bind('regola-1', 'automazione-1');

        $first = $this->dispatcher()->dispatch($this->event());
        $second = $this->dispatcher()->dispatch($this->event());
        $other = $this->dispatcher()->dispatch($this->event('richiesta:11'));

        $this->assertSame(1, $first->count(DispatchReport::DISPATCHED));
        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'duplicate', 'runId' => $first->runIds()[0]], $second->for('regola-1'));
        $this->assertSame(1, $other->count(DispatchReport::DISPATCHED));
        $this->assertSame(2, FlowRunRecord::query()->count());
    }

    public function test_occurrence_claimed_by_the_host_store_is_a_duplicate(): void
    {
        $this->bind('regola-1', 'automazione-1');
        $this->dedup->claims['regola-1|richiesta:10'] = true; // claimed elsewhere, no run yet

        $report = $this->dispatcher()->dispatch($this->event());

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'duplicate'], $report->for('regola-1'));
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_binding_already_in_chain_is_reported_as_cycle(): void
    {
        $this->bind('regola-1', 'automazione-1');
        $this->bind('regola-2', 'automazione-2');

        $report = $this->dispatcher()->dispatch($this->event(chain: ['regola-1']));

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'skipped', 'reason' => 'cycle'], $report->for('regola-1'));
        $this->assertSame(DispatchReport::DISPATCHED, $report->for('regola-2')['outcome'] ?? null);

        $run = FlowRunRecord::query()->findOrFail($report->runIds()[0]);
        $this->assertSame(['regola-1', 'regola-2'], $run->metadata['chain'] ?? null);
    }

    public function test_chain_depth_limit(): void
    {
        $this->bind('regola-4', 'automazione-1');

        $report = $this->dispatcher()->dispatch($this->event(chain: ['regola-1', 'regola-2', 'regola-3']));

        $this->assertSame(['bindingId' => 'regola-4', 'outcome' => 'skipped', 'reason' => 'cycle'], $report->for('regola-4'));
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_gate_is_not_consulted_for_cycles(): void
    {
        $this->bind('regola-1', 'automazione-1');

        $this->dispatcher()->dispatch($this->event(chain: ['regola-1']));

        $this->assertSame([], $this->gate->calls);
    }

    public function test_failure_on_one_binding_does_not_stop_the_others(): void
    {
        Log::spy();
        $this->bind('regola-1', 'definizione-inesistente');
        $this->bind('regola-2', 'automazione-2');

        $report = $this->dispatcher()->dispatch($this->event());

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'failed', 'reason' => DefinitionNotFoundException::class], $report->for('regola-1'));
        $this->assertSame(DispatchReport::DISPATCHED, $report->for('regola-2')['outcome'] ?? null);
        $this->assertSame(['regola-1|richiesta:10'], $this->dedup->released);
        $this->assertArrayNotHasKey('regola-1|richiesta:10', $this->dedup->claims);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['binding_id'] === 'regola-1'
            && ! array_key_exists('payload', $context)
            && ! str_contains((string) json_encode($context), 'richiesta_id'))->once();
    }

    public function test_failed_binding_can_start_again_once_the_cause_is_fixed(): void
    {
        $this->bind('regola-1', 'automazione-3');

        $this->assertSame(1, $this->dispatcher()->dispatch($this->event())->count(DispatchReport::FAILED));

        $this->publish('automazione-3');

        $this->assertSame(1, $this->dispatcher()->dispatch($this->event())->count(DispatchReport::DISPATCHED));
    }

    public function test_gate_exception_is_reported_as_failed_without_claiming(): void
    {
        $this->bind('regola-1', 'automazione-1');
        $this->bind('regola-2', 'automazione-2');
        $this->gate->script('regola-1', fn (): GateDecision => throw new RuntimeException('boom'));

        $report = $this->dispatcher()->dispatch($this->event());

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'failed', 'reason' => RuntimeException::class], $report->for('regola-1'));
        $this->assertSame(DispatchReport::DISPATCHED, $report->for('regola-2')['outcome'] ?? null);
        $this->assertSame([], $this->dedup->released);
    }

    public function test_deferred_job_restores_context_and_dispatches(): void
    {
        Queue::fake();
        RecordingContextResolver::$tenant = 'acme';
        $this->bind('regola-1', 'automazione-1');
        $this->gate->script('regola-1', GateDecision::defer(30));

        $this->dispatcher()->dispatch($this->event());

        $job = null;
        Queue::assertPushed(DeferredBindingJob::class, function (DeferredBindingJob $pushed) use (&$job): bool {
            $job = $pushed;

            return true;
        });
        $this->assertInstanceOf(DeferredBindingJob::class, $job);
        $this->assertSame(['tenant' => 'acme'], $job->executionContext);

        // the worker runs in another (no) tenant; the job must restore 'acme' first
        RecordingContextResolver::$tenant = null;
        Queue::swap($this->app->make('queue')); // real (sync) queue for the run itself
        $this->app['queue']->setDefaultDriver('sync');
        $job->handle($this->app);

        $this->assertSame('acme', $this->gate->calls[1]['tenant']);
        $this->assertNull(RecordingContextResolver::$tenant);
        $run = FlowRunRecord::query()->sole();
        $this->assertSame(['tenant' => 'acme'], $run->execution_context);
        $this->assertSame('regola-1', $run->metadata['binding_id'] ?? null);
    }

    public function test_deferred_job_stops_after_max_defers(): void
    {
        Queue::fake();
        $this->app['config']->set('laravel-flow-connect.dispatch.max_defers', 2);
        $this->bind('regola-1', 'automazione-1');
        $this->gate->script('regola-1', GateDecision::defer(10), GateDecision::defer(10), GateDecision::defer(10));

        $this->assertSame(1, $this->dispatcher()->dispatch($this->event())->count(DispatchReport::DEFERRED));
        $second = $this->dispatcher()->dispatchDeferred($this->event(), 'regola-1', 1);
        $third = $this->dispatcher()->dispatchDeferred($this->event(), 'regola-1', 2);

        $this->assertSame(DispatchReport::DEFERRED, $second->for('regola-1')['outcome'] ?? null);
        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'skipped', 'reason' => 'defer_limit'], $third->for('regola-1'));
        Queue::assertPushed(DeferredBindingJob::class, 2);
        Queue::assertPushed(DeferredBindingJob::class, fn (DeferredBindingJob $job): bool => $job->attempt === 2);
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_deferred_job_for_a_removed_binding_does_nothing(): void
    {
        $this->bind('regola-1', 'automazione-1');
        $this->repository->remove(self::TYPE, 'regola-1');

        (new DeferredBindingJob($this->event(), 'regola-1', 1, []))->handle($this->app);

        $this->assertSame([], $this->gate->calls);
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_repeat_event_after_the_claim_expired_is_a_duplicate_of_the_existing_run(): void
    {
        Log::spy();
        $this->bind('regola-1', 'automazione-1');

        $first = $this->dispatcher()->dispatch($this->event());
        $this->dedup->claims = []; // dedup TTL expired / host pruned its row

        $second = $this->dispatcher()->dispatch($this->event());

        $this->assertSame(
            ['bindingId' => 'regola-1', 'outcome' => 'duplicate', 'runId' => $first->runIds()[0]],
            $second->for('regola-1'),
        );
        $this->assertSame([], $this->dedup->released, 'the run exists: its claim must not be refunded');
        $this->assertSame(1, FlowRunRecord::query()->count());
        Log::shouldNotHaveReceived('warning');
    }

    public function test_run_created_concurrently_with_the_same_key_is_a_duplicate(): void
    {
        $this->bind('regola-1', 'automazione-1');
        $first = $this->dispatcher()->dispatch($this->event());
        $this->dedup->claims = [];

        // the pre-check misses the run (a concurrent worker inserted it meanwhile): the unique key decides
        $this->app->instance(RunRepository::class, new LateRunRepository($this->app->make(RunRepository::class)));

        $second = $this->dispatcher()->dispatch($this->event());

        $this->assertSame(
            ['bindingId' => 'regola-1', 'outcome' => 'duplicate', 'runId' => $first->runIds()[0]],
            $second->for('regola-1'),
        );
        $this->assertSame([], $this->dedup->released);
    }

    public function test_deferred_outcome_is_logged_without_payload(): void
    {
        Log::spy();
        $this->bind('regola-1', 'automazione-1');
        $this->gate->script('regola-1', GateDecision::skip('fuori_orario'));

        (new DeferredBindingJob($this->event(), 'regola-1', 1, []))->handle($this->app);

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context === [
            'binding_id' => 'regola-1',
            'trigger_type' => self::TYPE,
            'attempt' => 1,
            'outcome' => 'skipped',
            'reason' => 'fuori_orario',
        ])->once();
    }

    public function test_invalid_binding_queue_falls_back_to_the_configured_queue(): void
    {
        $this->app['config']->set('laravel-flow-connect.dispatch.queue', 'flows');
        $this->bind('regola-1', 'automazione-1', ['queue' => 5]);

        $report = $this->dispatcher()->dispatch($this->event());

        $this->assertSame('flows', FlowRunRecord::query()->findOrFail($report->runIds()[0])->queue);
    }
}

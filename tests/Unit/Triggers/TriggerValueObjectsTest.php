<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Triggers;

use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\DispatchReport;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\Support\AllowAllTriggerGate;
use Padosoft\LaravelFlowConnect\Support\CacheDedupStore;
use Padosoft\LaravelFlowConnect\Support\ConfigTriggerRepository;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

final class TriggerValueObjectsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaravelFlowConnectServiceProvider::class];
    }

    public function test_gate_decision_factories(): void
    {
        $this->assertTrue(GateDecision::allow()->allowed());
        $this->assertSame(GateDecision::ALLOW, GateDecision::allow()->outcome);

        $skip = GateDecision::skip('ambito');
        $this->assertFalse($skip->allowed());
        $this->assertSame(GateDecision::SKIP, $skip->outcome);
        $this->assertSame('ambito', $skip->reason);

        $defer = GateDecision::defer(30);
        $this->assertFalse($defer->allowed());
        $this->assertSame(GateDecision::DEFER, $defer->outcome);
        $this->assertSame(30, $defer->deferSeconds);
    }

    public function test_defer_requires_positive_seconds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GateDecision::defer(0);
    }

    public function test_skip_requires_a_reason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GateDecision::skip('  ');
    }

    public function test_trigger_event_requires_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TriggerEvent('', [], 'k');
    }

    public function test_trigger_event_requires_dedup_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TriggerEvent('richiesta.creata', [], '');
    }

    public function test_trigger_event_chain_must_be_a_list_of_strings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TriggerEvent('richiesta.creata', [], 'k', [], [1]);
    }

    public function test_trigger_binding_keeps_its_values(): void
    {
        $binding = new TriggerBinding('regola-1', 'automazione-x', 2, ['queue' => 'q'], ['automazione_id' => 7]);

        $this->assertSame('regola-1', $binding->id);
        $this->assertSame('automazione-x', $binding->definitionId);
        $this->assertSame(2, $binding->version);
        $this->assertSame(['queue' => 'q'], $binding->config);
        $this->assertSame(['automazione_id' => 7], $binding->metadata);
    }

    public function test_trigger_binding_requires_an_id(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TriggerBinding('', 'automazione-x', null, []);
    }

    public function test_dispatch_report_counts_and_run_ids(): void
    {
        $report = new DispatchReport([
            ['bindingId' => 'a', 'outcome' => 'dispatched', 'runId' => 'run-1'],
            ['bindingId' => 'b', 'outcome' => 'skipped', 'reason' => 'ambito'],
            ['bindingId' => 'c', 'outcome' => 'dispatched', 'runId' => 'run-2'],
            ['bindingId' => 'd', 'outcome' => 'failed', 'reason' => 'RuntimeException'],
        ]);

        $this->assertSame(['run-1', 'run-2'], $report->runIds());
        $this->assertSame(2, $report->count('dispatched'));
        $this->assertSame(1, $report->count('skipped'));
        $this->assertSame(0, $report->count('duplicate'));
        $this->assertSame('failed', $report->for('d')['outcome'] ?? null);
        $this->assertNull($report->for('missing'));
    }

    public function test_config_repository_filters_by_type(): void
    {
        $this->app['config']->set('laravel-flow-connect.bindings', [
            'richiesta.creata' => [
                ['id' => 'r1', 'definition' => 'automazione-1', 'version' => 3, 'config' => ['queue' => 'q'], 'metadata' => ['m' => 1]],
                ['id' => 'r2', 'definition' => 42],
            ],
            'timbratura.mancante' => [
                ['id' => 't1', 'definition' => 'automazione-2'],
            ],
        ]);

        $bindings = [...$this->app->make(ConfigTriggerRepository::class)->bindingsFor('richiesta.creata')];

        $this->assertCount(2, $bindings);
        $this->assertEquals(new TriggerBinding('r1', 'automazione-1', 3, ['queue' => 'q'], ['m' => 1]), $bindings[0]);
        $this->assertEquals(new TriggerBinding('r2', 42, null, []), $bindings[1]);
        $this->assertSame([], [...$this->app->make(ConfigTriggerRepository::class)->bindingsFor('nessuno')]);
    }

    public function test_config_repository_skips_malformed_entries(): void
    {
        $this->app['config']->set('laravel-flow-connect.bindings', [
            'richiesta.creata' => [
                ['definition' => 'senza-id'],
                ['id' => 'senza-definizione'],
                'non-un-array',
                ['id' => 'ok', 'definition' => 'automazione-1'],
            ],
        ]);

        $bindings = [...$this->app->make(ConfigTriggerRepository::class)->bindingsFor('richiesta.creata')];

        $this->assertCount(1, $bindings);
        $this->assertSame('ok', $bindings[0]->id);
    }

    public function test_provider_binds_the_standalone_defaults(): void
    {
        $this->assertInstanceOf(ConfigTriggerRepository::class, $this->app->make(TriggerRepository::class));
        $this->assertInstanceOf(AllowAllTriggerGate::class, $this->app->make(TriggerGate::class));
        $this->assertInstanceOf(CacheDedupStore::class, $this->app->make(DedupStore::class));
        $this->assertTrue($this->app->make(TriggerGate::class)->allows(
            new TriggerBinding('b', 'd', null, []),
            new TriggerEvent('t', [], 'k'),
        )->allowed());
    }
}

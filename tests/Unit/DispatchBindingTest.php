<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit;

use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlowConnect\DispatchReport;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\DispatchingTestCase;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerDispatcher;
use Padosoft\LaravelFlowConnect\TriggerEvent;

final class DispatchBindingTest extends DispatchingTestCase
{
    private function dispatcher(): TriggerDispatcher
    {
        return $this->app->make(TriggerDispatcher::class);
    }

    /**
     * @param  list<string>  $chain
     */
    private function event(string $key = 'k:1', array $chain = []): TriggerEvent
    {
        return new TriggerEvent('t', ['x' => 1], $key, [], $chain);
    }

    public function test_dispatches_only_the_given_binding_without_asking_the_repository(): void
    {
        $one = $this->bind('altro-tipo', 'regola-1', 'automazione-1', ['queue' => 'q1'], ['automazione_id' => 1]);
        $this->bind('t', 'regola-2', 'automazione-2');

        $report = $this->dispatcher()->dispatchBinding($one, $this->event());

        $this->assertSame(1, $report->count(DispatchReport::DISPATCHED));
        $this->assertCount(1, $report->entries);
        $run = FlowRunRecord::query()->findOrFail($report->runIds()[0]);
        $this->assertSame('automazione-1', $run->definition_name);
        $this->assertSame(['x' => 1], $run->input);
        $this->assertSame('q1', $run->queue);
        $this->assertSame(['automazione_id' => 1, 'binding_id' => 'regola-1', 'dedup_key' => 'k:1', 'chain' => ['regola-1']], $run->metadata);
        $this->assertSame(hash('sha256', 'regola-1|k:1'), $run->idempotency_key);
        $this->assertSame(1, FlowRunRecord::query()->count());
    }

    public function test_same_occurrence_twice_is_a_duplicate(): void
    {
        $binding = $this->bind('t', 'regola-1', 'automazione-1');

        $first = $this->dispatcher()->dispatchBinding($binding, $this->event());
        $second = $this->dispatcher()->dispatchBinding($binding, $this->event());

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'duplicate', 'runId' => $first->runIds()[0]], $second->for('regola-1'));
        $this->assertSame(1, FlowRunRecord::query()->count());
        $this->assertCount(1, $first->runIds());
    }

    public function test_dedup_expired_but_run_exists_reports_the_existing_run(): void
    {
        $binding = $this->bind('t', 'regola-1', 'automazione-1');
        $first = $this->dispatcher()->dispatchBinding($binding, $this->event());
        $this->dedup->claims = [];

        $second = $this->dispatcher()->dispatchBinding($binding, $this->event());

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'duplicate', 'runId' => $first->runIds()[0]], $second->for('regola-1'));
    }

    public function test_gate_skip_and_defer_apply(): void
    {
        $binding = $this->bind('t', 'regola-1', 'automazione-1');
        $this->gate->script('regola-1', GateDecision::skip('fuori_ambito'));

        $report = $this->dispatcher()->dispatchBinding($binding, $this->event());

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'skipped', 'reason' => 'fuori_ambito'], $report->for('regola-1'));
        $this->assertSame(0, FlowRunRecord::query()->count());
        $this->assertSame([], $this->dedup->claims);
    }

    public function test_cycle_guard_applies_and_skips_the_gate(): void
    {
        $binding = $this->bind('t', 'regola-1', 'automazione-1');

        $report = $this->dispatcher()->dispatchBinding($binding, $this->event('k:1', ['regola-1']));

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'skipped', 'reason' => 'cycle'], $report->for('regola-1'));
        $this->assertSame([], $this->gate->calls);
    }

    public function test_failure_is_reported_and_the_claim_released(): void
    {
        $binding = new TriggerBinding('regola-x', 'non-esiste', null, []);

        $report = $this->dispatcher()->dispatchBinding($binding, $this->event());

        $this->assertSame(1, $report->count(DispatchReport::FAILED));
        $this->assertSame([], $this->dedup->claims);
        $this->assertCount(1, $this->dedup->released);
    }
}

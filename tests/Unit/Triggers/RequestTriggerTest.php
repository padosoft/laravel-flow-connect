<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Triggers;

use InvalidArgumentException;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\DispatchingTestCase;
use Padosoft\LaravelFlowConnect\Triggers\RequestTrigger;
use Padosoft\LaravelFlowConnect\Triggers\TriggerTypes;

final class RequestTriggerTest extends DispatchingTestCase
{
    public function test_type_constants(): void
    {
        $this->assertSame('richiesta', TriggerTypes::REQUEST);
        $this->assertSame('orario', TriggerTypes::SCHEDULE);
    }

    public function test_fire_starts_the_binding_with_the_input_and_the_key(): void
    {
        $binding = $this->bind(TriggerTypes::REQUEST, 'regola-1', 'automazione-1', ['queue' => 'manuali']);

        $report = $this->app->make(RequestTrigger::class)->fire($binding, ['mese' => '2026-11'], 'chat:abc', ['azienda_id' => 3]);

        $this->assertCount(1, $report->runIds());
        $run = FlowRunRecord::query()->findOrFail($report->runIds()[0]);
        $this->assertSame(['mese' => '2026-11'], $run->input);
        $this->assertSame('chat:abc', $run->metadata['dedup_key'] ?? null);
        $this->assertSame(hash('sha256', 'regola-1|chat:abc'), $run->idempotency_key);
        $this->assertSame('manuali', $run->queue);
    }

    public function test_same_key_twice_starts_one_run(): void
    {
        $binding = $this->bind(TriggerTypes::REQUEST, 'regola-1', 'automazione-1');
        $trigger = $this->app->make(RequestTrigger::class);

        $trigger->fire($binding, [], 'chat:abc');
        $second = $trigger->fire($binding, [], 'chat:abc');
        $other = $trigger->fire($binding, [], 'chat:def');

        $this->assertSame('duplicate', $second->entries[0]['outcome']);
        $this->assertSame('dispatched', $other->entries[0]['outcome']);
        $this->assertSame(2, FlowRunRecord::query()->count());
    }

    public function test_the_gate_still_applies(): void
    {
        $binding = $this->bind(TriggerTypes::REQUEST, 'regola-1', 'automazione-1');
        $this->gate->script('regola-1', GateDecision::skip('quota'));

        $report = $this->app->make(RequestTrigger::class)->fire($binding, [], 'chat:abc');

        $this->assertSame(['bindingId' => 'regola-1', 'outcome' => 'skipped', 'reason' => 'quota'], $report->entries[0]);
    }

    public function test_empty_key_is_refused(): void
    {
        $binding = $this->bind(TriggerTypes::REQUEST, 'regola-1', 'automazione-1');

        $this->expectException(InvalidArgumentException::class);
        $this->app->make(RequestTrigger::class)->fire($binding, [], '  ');
    }
}

<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Closure;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * Answers from a queue of decisions per binding id (allow when empty) and
 * records every call, with the tenant active at that moment.
 */
final class ScriptedTriggerGate implements TriggerGate
{
    /** @var array<string, list<GateDecision|Closure(): GateDecision>> */
    public array $script = [];

    /** @var list<array{binding: string, tenant: mixed}> */
    public array $calls = [];

    public function script(string $bindingId, GateDecision|Closure ...$decisions): void
    {
        $this->script[$bindingId] = array_values($decisions);
    }

    public function allows(TriggerBinding $binding, TriggerEvent $event): GateDecision
    {
        $this->calls[] = ['binding' => $binding->id, 'tenant' => RecordingContextResolver::$tenant];

        $queue = $this->script[$binding->id] ?? [];
        $next = array_shift($queue) ?? GateDecision::allow();
        $this->script[$binding->id] = $queue;

        return $next instanceof Closure ? $next() : $next;
    }
}

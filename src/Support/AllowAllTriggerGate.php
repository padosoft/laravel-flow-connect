<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * Standalone default: every binding the repository returns may start.
 */
final class AllowAllTriggerGate implements TriggerGate
{
    public function allows(TriggerBinding $binding, TriggerEvent $event): GateDecision
    {
        return GateDecision::allow();
    }
}

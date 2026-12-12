<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Contracts;

use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * The host decides whether a binding starts for an event (scope, limits,
 * quick conditions).
 *
 * MUST NOT consume anything that cannot be given back: the gate runs before
 * the dedup claim, so a duplicate or a failed dispatch would waste it. Quotas
 * are consumed in {@see DedupStore::claim()} and given back in
 * {@see DedupStore::release()}.
 *
 * @api
 */
interface TriggerGate
{
    public function allows(TriggerBinding $binding, TriggerEvent $event): GateDecision;
}

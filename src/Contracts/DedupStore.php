<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Contracts;

use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * Makes sure one occurrence ($event->dedupKey) starts one binding at most
 * once. The claim must be atomic (unique insert, cache add): two workers
 * racing on the same occurrence get one id and one null.
 *
 * The claim is also the place where the host consumes quotas, because it is
 * the one step that can be undone: the dispatcher calls {@see self::release()}
 * when starting the run fails after a successful claim.
 *
 * @api
 */
interface DedupStore
{
    /**
     * Reserve the occurrence for this binding.
     *
     * @return string|null the claim id, or null when it was already claimed
     */
    public function claim(TriggerBinding $binding, TriggerEvent $event): ?string;

    /**
     * Give a claim back (and whatever it consumed). Unknown ids are ignored.
     */
    public function release(string $claimId): void;
}

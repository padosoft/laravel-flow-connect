<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Triggers;

use InvalidArgumentException;
use Padosoft\LaravelFlowConnect\DispatchReport;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerDispatcher;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * Starts one binding on demand (a button, a chat command, an API call of the
 * host). It listens to nothing: it only fires when called. The caller picks
 * the binding, so the cycle guard, gate, dedup and idempotency still apply
 * exactly as for any other trigger.
 *
 * @api
 */
final class RequestTrigger
{
    public function __construct(private readonly TriggerDispatcher $dispatcher) {}

    /**
     * @param  array<string, mixed>  $input  becomes the run input
     * @param  string  $idempotencyKey  one request = one key; the same key never starts the binding twice
     * @param  array<string, mixed>  $scope  carried on the event (gate, tenant)
     */
    public function fire(TriggerBinding $binding, array $input, string $idempotencyKey, array $scope = []): DispatchReport
    {
        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('A request trigger needs a non-empty idempotency key.');
        }

        return $this->dispatcher->dispatchBinding($binding, new TriggerEvent(
            type: TriggerTypes::REQUEST,
            payload: $input,
            dedupKey: $idempotencyKey,
            scope: $scope,
        ));
    }
}

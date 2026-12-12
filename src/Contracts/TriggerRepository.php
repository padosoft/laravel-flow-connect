<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Contracts;

use Padosoft\LaravelFlowConnect\TriggerBinding;

/**
 * Where the bindings live — usually the host's database. Only ACTIVE bindings
 * of the given type, narrowed by $scope, are returned.
 *
 * @api
 */
interface TriggerRepository
{
    /**
     * @param  array<string, mixed>  $scope
     * @return iterable<TriggerBinding>
     */
    public function bindingsFor(string $triggerType, array $scope = []): iterable;
}

<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\TriggerBinding;

final class InMemoryTriggerRepository implements TriggerRepository
{
    /** @var array<string, list<TriggerBinding>> */
    public array $bindings = [];

    public function add(string $type, TriggerBinding $binding): void
    {
        $this->bindings[$type][] = $binding;
    }

    public function remove(string $type, string $bindingId): void
    {
        $this->bindings[$type] = array_values(array_filter(
            $this->bindings[$type] ?? [],
            static fn (TriggerBinding $b): bool => $b->id !== $bindingId,
        ));
    }

    public function bindingsFor(string $triggerType, array $scope = []): iterable
    {
        return $this->bindings[$triggerType] ?? [];
    }
}

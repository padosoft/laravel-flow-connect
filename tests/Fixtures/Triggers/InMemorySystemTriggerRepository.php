<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Padosoft\LaravelFlowConnect\Contracts\SystemTriggerRepository;
use Padosoft\LaravelFlowConnect\TriggerBinding;

final class InMemorySystemTriggerRepository implements SystemTriggerRepository
{
    /** @var array<string, list<TriggerBinding>> */
    public array $bindings = [];

    public int $calls = 0;

    public function add(string $type, TriggerBinding $binding): void
    {
        $this->bindings[$type][] = $binding;
    }

    public function bindingsForSystem(string $triggerType): iterable
    {
        $this->calls++;

        return $this->bindings[$triggerType] ?? [];
    }
}

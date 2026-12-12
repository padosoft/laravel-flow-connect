<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

final class InMemoryDedupStore implements DedupStore
{
    /** @var array<string, true> */
    public array $claims = [];

    /** @var list<string> */
    public array $released = [];

    public function claim(TriggerBinding $binding, TriggerEvent $event): ?string
    {
        $id = $binding->id.'|'.$event->dedupKey;

        if (isset($this->claims[$id])) {
            return null;
        }

        $this->claims[$id] = true;

        return $id;
    }

    public function release(string $claimId): void
    {
        unset($this->claims[$claimId]);
        $this->released[] = $claimId;
    }
}

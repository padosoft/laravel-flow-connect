<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\Models\FlowRunRecord;

/**
 * Misses the first idempotency-key lookup, as if a concurrent worker had
 * inserted the run right after it.
 */
final class LateRunRepository implements RunRepository
{
    private int $lookups = 0;

    public function __construct(private readonly RunRepository $inner) {}

    public function create(array $attributes): FlowRunRecord
    {
        return $this->inner->create($attributes);
    }

    public function update(string $runId, array $attributes): FlowRunRecord
    {
        return $this->inner->update($runId, $attributes);
    }

    public function find(string $runId): ?FlowRunRecord
    {
        return $this->inner->find($runId);
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?FlowRunRecord
    {
        return $this->lookups++ === 0 ? null : $this->inner->findByIdempotencyKey($idempotencyKey);
    }
}

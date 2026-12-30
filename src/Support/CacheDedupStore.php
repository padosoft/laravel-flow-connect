<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * Standalone default: an atomic `Cache::add()` per binding and occurrence,
 * kept for `laravel-flow-connect.dedup.ttl_seconds`. The claim id is the
 * cache key itself; {@see self::release()} only forgets keys it could have
 * produced.
 *
 * Use a shared store (redis, database) in production: the array store only
 * deduplicates inside one process.
 *
 * When an {@see ExecutionContextResolver} is available and capture() is
 * non-empty, the claim key includes that context so two tenants that reuse
 * the same binding id do not share a claim. An empty context keeps the 2.1
 * key, so owned single-tenant hosts are unchanged.
 */
final class CacheDedupStore implements DedupStore
{
    private const PREFIX = 'flow-connect:dedup:';

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ?string $store = null,
        private readonly int $ttlSeconds = 86400,
        private readonly ?ExecutionContextResolver $context = null,
    ) {}

    public function claim(TriggerBinding $binding, TriggerEvent $event): ?string
    {
        $key = self::PREFIX.$this->tenantFragment().sha1($binding->id).':'.sha1($event->dedupKey);

        return $this->repository()->add($key, 1, max(1, $this->ttlSeconds)) ? $key : null;
    }

    public function release(string $claimId): void
    {
        if (! str_starts_with($claimId, self::PREFIX)) {
            return;
        }

        $this->repository()->forget($claimId);
    }

    private function repository(): Repository
    {
        return $this->cache->store($this->store);
    }

    private function tenantFragment(): string
    {
        if ($this->context === null) {
            return '';
        }

        $captured = $this->context->capture();

        if ($captured === []) {
            return '';
        }

        return sha1((string) json_encode($captured)).':';
    }
}

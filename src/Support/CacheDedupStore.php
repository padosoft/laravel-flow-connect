<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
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
 */
final class CacheDedupStore implements DedupStore
{
    private const PREFIX = 'flow-connect:dedup:';

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ?string $store = null,
        private readonly int $ttlSeconds = 86400,
    ) {}

    public function claim(TriggerBinding $binding, TriggerEvent $event): ?string
    {
        $key = self::PREFIX.sha1($binding->id).':'.sha1($event->dedupKey);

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
}

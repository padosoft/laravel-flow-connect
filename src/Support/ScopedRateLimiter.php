<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

/**
 * Fixed-window limiter per scope (tenant, company, binding…), on the cache
 * store `laravel-flow-connect.rate_limiter.store` (redis by default: the
 * counters must be shared by every worker).
 *
 * Each window is one atomic cache increment, so concurrent callers can never
 * both take the last slot. The per-minute window is only touched when the
 * per-second one let the call through, so a burst rejected by the second
 * window does not eat the minute budget.
 *
 * @api
 */
final class ScopedRateLimiter
{
    private const PREFIX = 'flow-connect:rate:';

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * Take one slot for $scope.
     *
     * @return int 0 when the call may proceed, otherwise the seconds to wait
     */
    public function attempt(string $scope, int $perSecond, ?int $perMinute = null): int
    {
        if (trim($scope) === '') {
            throw new InvalidArgumentException('The rate limiter scope must not be empty.');
        }

        if ($perSecond < 1) {
            throw new InvalidArgumentException(sprintf('perSecond must be at least 1, got %d.', $perSecond));
        }

        if ($perMinute !== null && $perMinute < 1) {
            throw new InvalidArgumentException(sprintf('perMinute must be at least 1 when given, got %d.', $perMinute));
        }

        $limiter = $this->limiter();
        $base = self::PREFIX.$scope;

        $wait = $this->take($limiter, $base.':s', $perSecond, 1);

        if ($wait > 0 || $perMinute === null) {
            return $wait;
        }

        return $this->take($limiter, $base.':m', $perMinute, 60);
    }

    /**
     * Take one slot in a long fixed window (hour, day…), e.g. 200 launches a
     * day per customer: `attemptWindow('company:3', 200, 86400)`. The window
     * starts at the first call and the increment is atomic, like `attempt()`.
     *
     * @return int 0 when the call may proceed, otherwise the seconds until the window resets
     */
    public function attemptWindow(string $scope, int $max, int $windowSeconds): int
    {
        $this->assertWindow($scope, $max, $windowSeconds);

        return $this->take($this->limiter(), $this->windowKey($scope, $windowSeconds), $max, $windowSeconds);
    }

    /**
     * Slots left in the current window, without taking one.
     */
    public function remaining(string $scope, int $max, int $windowSeconds): int
    {
        $this->assertWindow($scope, $max, $windowSeconds);

        return max(0, $max - $this->limiter()->attempts($this->windowKey($scope, $windowSeconds)));
    }

    private function windowKey(string $scope, int $windowSeconds): string
    {
        return self::PREFIX.$scope.':w'.$windowSeconds;
    }

    private function assertWindow(string $scope, int $max, int $windowSeconds): void
    {
        if (trim($scope) === '') {
            throw new InvalidArgumentException('The rate limiter scope must not be empty.');
        }

        if ($max < 1) {
            throw new InvalidArgumentException(sprintf('max must be at least 1, got %d.', $max));
        }

        if ($windowSeconds < 1) {
            throw new InvalidArgumentException(sprintf('windowSeconds must be at least 1, got %d.', $windowSeconds));
        }
    }

    private function take(RateLimiter $limiter, string $key, int $max, int $decaySeconds): int
    {
        if ($limiter->hit($key, $decaySeconds) <= $max) {
            return 0;
        }

        return max(1, $limiter->availableIn($key));
    }

    private function limiter(): RateLimiter
    {
        $store = $this->config->get('laravel-flow-connect.rate_limiter.store');

        return new RateLimiter($this->cache->store(is_string($store) && $store !== '' ? $store : null));
    }
}

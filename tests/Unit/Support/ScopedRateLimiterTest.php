<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Support;

use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\Support\ScopedRateLimiter;

final class ScopedRateLimiterTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaravelFlowConnectServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('laravel-flow-connect.rate_limiter.store', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    private function limiter(): ScopedRateLimiter
    {
        return $this->app->make(ScopedRateLimiter::class);
    }

    public function test_allows_up_to_limit_per_second(): void
    {
        $limiter = $this->limiter();

        $this->assertSame(0, $limiter->attempt('tenant:a', 3));
        $this->assertSame(0, $limiter->attempt('tenant:a', 3));
        $this->assertSame(0, $limiter->attempt('tenant:a', 3));
        $this->assertSame(1, $limiter->attempt('tenant:a', 3));
    }

    public function test_window_resets_after_one_second(): void
    {
        $limiter = $this->limiter();
        $limiter->attempt('tenant:a', 1);
        $this->assertSame(1, $limiter->attempt('tenant:a', 1));

        $this->travel(1)->seconds();

        $this->assertSame(0, $limiter->attempt('tenant:a', 1));
    }

    public function test_scopes_are_independent(): void
    {
        $limiter = $this->limiter();
        $limiter->attempt('tenant:a', 1);

        $this->assertSame(1, $limiter->attempt('tenant:a', 1));
        $this->assertSame(0, $limiter->attempt('tenant:b', 1));
    }

    public function test_per_minute_limit_returns_seconds_until_the_minute_window_resets(): void
    {
        $limiter = $this->limiter();

        $this->assertSame(0, $limiter->attempt('tenant:a', 10, 2));
        $this->travel(1)->seconds();
        $this->assertSame(0, $limiter->attempt('tenant:a', 10, 2));
        $this->travel(1)->seconds();

        // per-second budget is free, the minute is spent: wait for the rest of the minute
        $this->assertSame(58, $limiter->attempt('tenant:a', 10, 2));

        $this->travel(58)->seconds();
        $this->assertSame(0, $limiter->attempt('tenant:a', 10, 2));
    }

    public function test_per_second_block_does_not_consume_the_minute_budget(): void
    {
        $limiter = $this->limiter();

        $this->assertSame(0, $limiter->attempt('tenant:a', 1, 2));
        $this->assertSame(1, $limiter->attempt('tenant:a', 1, 2));
        $this->assertSame(1, $limiter->attempt('tenant:a', 1, 2));
        $this->travel(1)->seconds();

        $this->assertSame(0, $limiter->attempt('tenant:a', 1, 2));
    }

    public function test_per_second_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->limiter()->attempt('tenant:a', 0);
    }

    public function test_per_minute_must_be_positive_when_given(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->limiter()->attempt('tenant:a', 1, 0);
    }

    public function test_scope_must_not_be_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->limiter()->attempt('', 1);
    }
}

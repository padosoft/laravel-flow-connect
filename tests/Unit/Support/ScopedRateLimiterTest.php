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

    public function test_window_limit_allows_max_then_reports_the_seconds_left(): void
    {
        $limiter = $this->limiter();

        $this->assertSame(0, $limiter->attemptWindow('company:3', 2, 86400));
        $this->assertSame(0, $limiter->attemptWindow('company:3', 2, 86400));
        $this->assertSame(86400, $limiter->attemptWindow('company:3', 2, 86400));

        $this->travel(3600)->seconds();
        $this->assertSame(82800, $limiter->attemptWindow('company:3', 2, 86400));
    }

    public function test_window_resets_when_it_expires(): void
    {
        $limiter = $this->limiter();
        $limiter->attemptWindow('company:3', 1, 3600);
        $this->assertGreaterThan(0, $limiter->attemptWindow('company:3', 1, 3600));

        $this->travel(3600)->seconds();

        $this->assertSame(0, $limiter->attemptWindow('company:3', 1, 3600));
    }

    public function test_remaining_does_not_take_a_slot(): void
    {
        $limiter = $this->limiter();

        $this->assertSame(3, $limiter->remaining('company:3', 3, 86400));
        $this->assertSame(3, $limiter->remaining('company:3', 3, 86400));
        $limiter->attemptWindow('company:3', 3, 86400);
        $this->assertSame(2, $limiter->remaining('company:3', 3, 86400));
        $limiter->attemptWindow('company:3', 3, 86400);
        $limiter->attemptWindow('company:3', 3, 86400);
        $limiter->attemptWindow('company:3', 3, 86400);
        $this->assertSame(0, $limiter->remaining('company:3', 3, 86400));
    }

    public function test_window_scopes_and_window_lengths_are_independent(): void
    {
        $limiter = $this->limiter();
        $limiter->attemptWindow('company:3', 1, 86400);

        $this->assertSame(0, $limiter->attemptWindow('company:4', 1, 86400));
        $this->assertSame(0, $limiter->attemptWindow('company:3', 1, 3600));
        $this->assertSame(0, $limiter->attempt('company:3', 1));
    }

    public function test_window_arguments_are_validated(): void
    {
        $limiter = $this->limiter();

        foreach ([[' ', 1, 60], ['a', 0, 60], ['a', 1, 0]] as [$scope, $max, $window]) {
            try {
                $limiter->attemptWindow($scope, $max, $window);
                $this->fail('attemptWindow accepted bad arguments');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $limiter->remaining($scope, $max, $window);
                $this->fail('remaining accepted bad arguments');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

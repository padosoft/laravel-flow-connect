<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Support;

use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerEvent;

final class CacheDedupStoreTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaravelFlowConnectServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('laravel-flow-connect.dedup.store', 'array');
        $app['config']->set('laravel-flow-connect.dedup.ttl_seconds', 60);
    }

    private function binding(string $id): TriggerBinding
    {
        return new TriggerBinding($id, 'automazione-1', null, []);
    }

    private function event(string $dedupKey): TriggerEvent
    {
        return new TriggerEvent('richiesta.creata', ['id' => 1], $dedupKey);
    }

    public function test_cache_dedup_claims_once(): void
    {
        $store = $this->app->make(DedupStore::class);

        $first = $store->claim($this->binding('b1'), $this->event('k'));
        $this->assertIsString($first);
        $this->assertNotSame('', $first);
        $this->assertNull($store->claim($this->binding('b1'), $this->event('k')));
        $this->assertIsString($store->claim($this->binding('b2'), $this->event('k')));
        $this->assertIsString($store->claim($this->binding('b1'), $this->event('other')));
    }

    public function test_release_frees_the_claim(): void
    {
        $store = $this->app->make(DedupStore::class);

        $claimId = $store->claim($this->binding('b1'), $this->event('k'));
        $this->assertNotNull($claimId);

        $store->release($claimId);

        $this->assertIsString($store->claim($this->binding('b1'), $this->event('k')));
    }

    public function test_claim_expires_after_ttl(): void
    {
        $store = $this->app->make(DedupStore::class);

        $this->assertNotNull($store->claim($this->binding('b1'), $this->event('k')));
        $this->travel(61)->seconds();

        $this->assertNotNull($store->claim($this->binding('b1'), $this->event('k')));
    }

    public function test_release_of_an_unknown_claim_is_harmless(): void
    {
        $this->app->make(DedupStore::class)->release('flow-connect:dedup:nothing');
        $this->addToAssertionCount(1);
    }
}

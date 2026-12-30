<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Embedded;

use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlowConnect\Support\CacheDedupStore;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\DispatchingTestCase;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\RecordingContextResolver;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerDispatcher;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * Owned mode ignores binding config['context'] and keeps the 2.1 cache key.
 */
final class OwnedModeUnchangedTest extends DispatchingTestCase
{
    public function test_binding_context_is_ignored_in_owned_mode(): void
    {
        RecordingContextResolver::$tenant = 'already-active';
        $binding = new TriggerBinding('regola-1', 'automazione-1', null, [
            'context' => ['tenant' => 'someone-else', 'org_id' => 'conflict'],
        ]);

        $report = $this->app->make(TriggerDispatcher::class)->dispatchBinding(
            $binding,
            new TriggerEvent('richiesta', ['id' => 1], 'k:1'),
        );

        $this->assertSame('dispatched', $report->for('regola-1')['outcome'] ?? null);
        $run = FlowRunRecord::query()->sole();
        $this->assertSame(['tenant' => 'already-active'], $run->execution_context);
    }

    public function test_cache_dedup_key_stays_the_2_1_shape_in_owned_mode(): void
    {
        RecordingContextResolver::$tenant = 'acme';
        $store = new CacheDedupStore($this->app->make('cache'), 'array', 60, $this->app->make(RecordingContextResolver::class));
        $binding = new TriggerBinding('b1', 'automazione-1', null, []);
        $event = new TriggerEvent('richiesta', [], 'k');

        $claim = $store->claim($binding, $event);

        $this->assertSame('flow-connect:dedup:'.sha1('b1').':'.sha1('k'), $claim);
    }
}

<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlowConnect\TriggerDispatcher;
use Padosoft\LaravelFlowConnect\TriggerEvent;

/**
 * A binding whose gate answered `defer`, evaluated again later.
 *
 * The host context (tenant) captured at dispatch travels in the payload and
 * is restored BEFORE anything is resolved or read — the repository, gate and
 * dedup store are built inside the restored context, never re-read from the
 * database to decide which database to use.
 *
 * @internal
 */
final class DeferredBindingJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  array<string, mixed>  $executionContext
     */
    public function __construct(
        public readonly TriggerEvent $event,
        public readonly string $bindingId,
        public readonly int $attempt,
        public readonly array $executionContext,
    ) {}

    public function handle(Container $container): void
    {
        /** @var ExecutionContextResolver $resolver */
        $resolver = $container->make(ExecutionContextResolver::class);

        $resolver->restore($this->executionContext, function () use ($container): void {
            /** @var TriggerDispatcher $dispatcher */
            $dispatcher = $container->make(TriggerDispatcher::class);
            $report = $dispatcher->dispatchDeferred($this->event, $this->bindingId, $this->attempt);

            // Nobody awaits a queued job: log the outcome (never the payload).
            foreach ($report->entries as $entry) {
                Log::info('laravel-flow-connect: deferred binding evaluated.', array_filter([
                    'binding_id' => $entry['bindingId'],
                    'trigger_type' => $this->event->type,
                    'attempt' => $this->attempt,
                    'outcome' => $entry['outcome'],
                    'reason' => $entry['reason'] ?? null,
                ], static fn (mixed $value): bool => $value !== null));
            }
        });
    }
}

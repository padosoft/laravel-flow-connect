<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\Jobs\DeferredBindingJob;
use Padosoft\LaravelFlowConnect\Support\EmbeddedScheduleGuard;
use Padosoft\LaravelFlowConnect\Support\TriggerContext;
use Throwable;

/**
 * From a host event to persisted flow runs.
 *
 * For every binding the host's {@see TriggerRepository} returns for the
 * event type and scope, in this order:
 *
 *  1. cycle guard — the binding is already in `$event->chain`, or the chain
 *     reached `dispatch.max_chain_depth`: `skipped` (reason `cycle`), the gate
 *     is not consulted;
 *  2. {@see TriggerGate}: `skip` → `skipped` with the gate's reason; `defer`
 *     → a {@see DeferredBindingJob} delayed by the requested seconds →
 *     `deferred`;
 *  3. a run with the same idempotency key already exists (dedup claim
 *     expired or pruned) → `duplicate` with that `runId`, nothing claimed;
 *     {@see DedupStore::claim()}: null → `duplicate`;
 *  4. {@see FlowEngine::dispatchDefinition()} with the event payload as input,
 *     a stable idempotency key, `metadata` = binding metadata plus
 *     `binding_id`, `dedup_key` and `chain`, and the queue from
 *     `binding->config['queue']` (fallback `dispatch.queue`) → `dispatched`;
 *  5. anything thrown in 2–4 → `failed` (reason = exception class), the claim
 *     is released, a warning without payload is logged, and the next binding
 *     is processed anyway — except a unique-key clash on the idempotency key
 *     (a concurrent worker started the same run): `duplicate` with that
 *     run's id, claim kept.
 *
 * @api
 */
final class TriggerDispatcher
{
    public const REASON_CYCLE = 'cycle';

    public const REASON_DEFER_LIMIT = 'defer_limit';

    public function __construct(
        private readonly TriggerRepository $repository,
        private readonly TriggerGate $gate,
        private readonly DedupStore $dedup,
        private readonly FlowEngine $engine,
        private readonly ExecutionContextResolver $context,
        private readonly BusDispatcher $bus,
        private readonly ConfigRepository $config,
        private readonly Container $container,
        private readonly ?TriggerContext $triggerContext = null,
    ) {}

    public function dispatch(TriggerEvent $event): DispatchReport
    {
        $entries = [];

        foreach ($this->repository->bindingsFor($event->type, $event->scope) as $binding) {
            $entries[] = $this->process($binding, $event, 0);
        }

        return new DispatchReport($entries);
    }

    /**
     * The same steps as {@see self::dispatch()} (cycle guard, gate, dedup,
     * idempotency, start, errors) for one binding the caller already holds —
     * a manual request or a due schedule — without asking the repository.
     */
    public function dispatchBinding(TriggerBinding $binding, TriggerEvent $event): DispatchReport
    {
        return new DispatchReport([$this->process($binding, $event, 0)]);
    }

    /**
     * Re-evaluate one binding after a gate deferral. A binding that no longer
     * exists (deleted, disabled, out of scope) yields an empty report.
     *
     * @internal called by {@see DeferredBindingJob} inside the restored context
     */
    public function dispatchDeferred(TriggerEvent $event, string $bindingId, int $attempt): DispatchReport
    {
        foreach ($this->repository->bindingsFor($event->type, $event->scope) as $binding) {
            if ($binding->id === $bindingId) {
                return new DispatchReport([$this->process($binding, $event, $attempt)]);
            }
        }

        return new DispatchReport([]);
    }

    /**
     * @return array{bindingId: string, outcome: 'dispatched'|'skipped'|'deferred'|'duplicate'|'failed', reason?: string, runId?: string}
     */
    private function process(TriggerBinding $binding, TriggerEvent $event, int $attempt): array
    {
        if (in_array($binding->id, $event->chain, true) || count($event->chain) >= $this->maxChainDepth()) {
            return ['bindingId' => $binding->id, 'outcome' => DispatchReport::SKIPPED, 'reason' => self::REASON_CYCLE];
        }

        try {
            if (! EmbeddedScheduleGuard::isEmbedded($this->config)) {
                return $this->evaluate($binding, $event, $attempt);
            }

            $bindingContext = TriggerContext::fromConfig($binding->config['context'] ?? null);

            if ($bindingContext === false) {
                return ['bindingId' => $binding->id, 'outcome' => DispatchReport::FAILED, 'reason' => 'invalid_context'];
            }

            return $this->contexts()->run($bindingContext ?? [], fn (): array => $this->evaluate($binding, $event, $attempt));
        } catch (Throwable $e) {
            Log::warning('laravel-flow-connect: trigger binding failed.', [
                'binding_id' => $binding->id,
                'trigger_type' => $event->type,
                'exception' => $e::class,
            ]);

            return ['bindingId' => $binding->id, 'outcome' => DispatchReport::FAILED, 'reason' => $e::class];
        }
    }

    private function contexts(): TriggerContext
    {
        return $this->triggerContext ?? $this->container->make(TriggerContext::class);
    }

    /**
     * @return array{bindingId: string, outcome: 'dispatched'|'skipped'|'deferred'|'duplicate'|'failed', reason?: string, runId?: string}
     */
    private function evaluate(TriggerBinding $binding, TriggerEvent $event, int $attempt): array
    {
        $claimId = null;

        try {
            $decision = $this->gate->allows($binding, $event);

            if ($decision->outcome === GateDecision::SKIP) {
                return ['bindingId' => $binding->id, 'outcome' => DispatchReport::SKIPPED, 'reason' => (string) $decision->reason];
            }

            if ($decision->outcome === GateDecision::DEFER) {
                return $this->defer($binding, $event, $attempt, $decision->deferSeconds);
            }

            $idempotencyKey = hash('sha256', $binding->id.'|'.$event->dedupKey);
            $existingRunId = $this->existingRunId($idempotencyKey);

            if ($existingRunId !== null) {
                return ['bindingId' => $binding->id, 'outcome' => DispatchReport::DUPLICATE, 'runId' => $existingRunId];
            }

            $claimId = $this->dedup->claim($binding, $event);

            if ($claimId === null) {
                return ['bindingId' => $binding->id, 'outcome' => DispatchReport::DUPLICATE];
            }

            $knownBeforeDispatch = $this->existingRunId($idempotencyKey);

            $runId = $this->engine->dispatchDefinition(
                $binding->definitionId,
                $binding->version,
                $event->payload,
                FlowExecutionOptions::make(
                    idempotencyKey: $idempotencyKey,
                    metadata: $this->metadata($binding, $event),
                    queue: $this->queueFor($binding),
                ),
            );

            // Core 3.1+ returns the existing run for a reused key instead of
            // throwing. If that run was already stored before this dispatch,
            // the occurrence is a duplicate.
            if ($knownBeforeDispatch !== null && $knownBeforeDispatch === $runId) {
                return ['bindingId' => $binding->id, 'outcome' => DispatchReport::DUPLICATE, 'runId' => $runId];
            }

            return ['bindingId' => $binding->id, 'outcome' => DispatchReport::DISPATCHED, 'runId' => $runId];
        } catch (Throwable $e) {
            $existingRunId = $e instanceof UniqueConstraintViolationException && isset($idempotencyKey)
                ? $this->existingRunId($idempotencyKey)
                : null;

            if ($existingRunId !== null) {
                return ['bindingId' => $binding->id, 'outcome' => DispatchReport::DUPLICATE, 'runId' => $existingRunId];
            }

            if ($claimId !== null) {
                $this->releaseQuietly($claimId, $binding, $event);
            }

            Log::warning('laravel-flow-connect: trigger binding failed.', [
                'binding_id' => $binding->id,
                'trigger_type' => $event->type,
                'exception' => $e::class,
            ]);

            return ['bindingId' => $binding->id, 'outcome' => DispatchReport::FAILED, 'reason' => $e::class];
        }
    }

    /**
     * @return array{bindingId: string, outcome: 'deferred'|'skipped', reason?: string}
     */
    private function defer(TriggerBinding $binding, TriggerEvent $event, int $attempt, int $seconds): array
    {
        if ($attempt >= $this->maxDefers()) {
            return ['bindingId' => $binding->id, 'outcome' => DispatchReport::SKIPPED, 'reason' => self::REASON_DEFER_LIMIT];
        }

        $job = new DeferredBindingJob($event, $binding->id, $attempt + 1, $this->context->capture());
        $job->delay($seconds);

        $queue = $this->queueFor($binding);

        if ($queue !== null) {
            $job->onQueue($queue);
        }

        $this->bus->dispatch($job);

        return ['bindingId' => $binding->id, 'outcome' => DispatchReport::DEFERRED];
    }

    /**
     * Binding metadata plus the trigger keys. The trigger keys win, so a
     * binding cannot forge the chain the cycle guard relies on.
     *
     * @return array<string, scalar|array<mixed>|null>
     */
    private function metadata(TriggerBinding $binding, TriggerEvent $event): array
    {
        return array_merge($binding->metadata, [
            'binding_id' => $binding->id,
            'dedup_key' => $event->dedupKey,
            'chain' => [...$event->chain, $binding->id],
        ]);
    }

    private function queueFor(TriggerBinding $binding): ?string
    {
        foreach ([$binding->config['queue'] ?? null, $this->config->get('laravel-flow-connect.dispatch.queue')] as $queue) {
            if (is_string($queue) && trim($queue) !== '') {
                return $queue;
            }
        }

        return null;
    }

    /**
     * Id of the run already started with this idempotency key, if any. A
     * failing lookup is treated as "none": the unique key still protects.
     */
    private function existingRunId(string $idempotencyKey): ?string
    {
        try {
            if ($this->container->bound(FlowStore::class)) {
                $fromStore = $this->container->make(FlowStore::class)->runs()->findByIdempotencyKey($idempotencyKey)?->id;

                if ($fromStore !== null) {
                    return $fromStore;
                }
            }

            /** @var RunRepository $runs */
            $runs = $this->container->make(RunRepository::class);

            return $runs->findByIdempotencyKey($idempotencyKey)?->id;
        } catch (Throwable) {
            return null;
        }
    }

    private function releaseQuietly(string $claimId, TriggerBinding $binding, TriggerEvent $event): void
    {
        try {
            $this->dedup->release($claimId);
        } catch (Throwable $e) {
            Log::warning('laravel-flow-connect: dedup claim release failed.', [
                'binding_id' => $binding->id,
                'trigger_type' => $event->type,
                'exception' => $e::class,
            ]);
        }
    }

    private function maxChainDepth(): int
    {
        return $this->positiveConfig('laravel-flow-connect.dispatch.max_chain_depth', 3);
    }

    private function maxDefers(): int
    {
        return $this->positiveConfig('laravel-flow-connect.dispatch.max_defers', 3);
    }

    private function positiveConfig(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : $default;
    }
}

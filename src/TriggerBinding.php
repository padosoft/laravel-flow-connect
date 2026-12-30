<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect;

use InvalidArgumentException;

/**
 * One host rule that starts a persisted flow definition when a trigger of a
 * given type fires. Built by the host's {@see Contracts\TriggerRepository},
 * typically from its own database.
 *
 * `$config` is free-form host data the {@see Contracts\TriggerGate} reads
 * (lead time, hour, quick conditions, …); the dispatcher itself reads
 * `$config['queue']`, the queue of the run it starts, and `$config['context']`,
 * the execution-context array restored before the gate and the dispatch.
 * `$metadata` is copied onto the run (`flow_runs.metadata`).
 *
 * @api
 */
final readonly class TriggerBinding
{
    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, scalar|array<mixed>|null>  $metadata
     */
    public function __construct(
        public string $id,
        public int|string $definitionId,
        public ?int $version,
        public array $config,
        public array $metadata = [],
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('A trigger binding needs a non-empty id.');
        }

        if ($definitionId === '' || (is_int($definitionId) && $definitionId < 1)) {
            throw new InvalidArgumentException(sprintf('Trigger binding [%s] needs a definition name or a positive definition id.', $id));
        }
    }
}

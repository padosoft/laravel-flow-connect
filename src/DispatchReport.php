<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect;

/**
 * What {@see TriggerDispatcher::dispatch()} did with each binding, in order.
 *
 * Outcomes: `dispatched` (a run was started, `runId` set), `skipped` (gate
 * said no, the binding was already in the event chain — reason `cycle` — or
 * a deferral ran out — reason `defer_limit`), `deferred` (gate asked to
 * retry later; a delayed job was queued), `duplicate` (the dedup store had
 * already claimed this occurrence), `failed` (starting the run threw; the
 * reason is the exception class and the claim was released).
 *
 * @phpstan-type Entry array{bindingId: string, outcome: 'dispatched'|'skipped'|'deferred'|'duplicate'|'failed', reason?: string, runId?: string}
 *
 * @api
 */
final readonly class DispatchReport
{
    public const DISPATCHED = 'dispatched';

    public const SKIPPED = 'skipped';

    public const DEFERRED = 'deferred';

    public const DUPLICATE = 'duplicate';

    public const FAILED = 'failed';

    /**
     * @param  list<Entry>  $entries
     */
    public function __construct(public array $entries) {}

    /**
     * Ids of the runs started, in binding order.
     *
     * @return list<string>
     */
    public function runIds(): array
    {
        $ids = [];

        foreach ($this->entries as $entry) {
            if (isset($entry['runId'])) {
                $ids[] = $entry['runId'];
            }
        }

        return $ids;
    }

    public function count(string $outcome): int
    {
        return count(array_filter($this->entries, static fn (array $entry): bool => $entry['outcome'] === $outcome));
    }

    /**
     * The entry of one binding, or null when the binding was not considered.
     *
     * @return Entry|null
     */
    public function for(string $bindingId): ?array
    {
        foreach ($this->entries as $entry) {
            if ($entry['bindingId'] === $bindingId) {
                return $entry;
            }
        }

        return null;
    }
}

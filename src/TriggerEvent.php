<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect;

use InvalidArgumentException;

/**
 * Something happened in the host that may start flows.
 *
 * `$payload` carries only ids and plain values (it becomes the run input and
 * travels in queued jobs); `$dedupKey` identifies this occurrence, so the same
 * occurrence never starts the same binding twice; `$scope` narrows the
 * bindings the repository returns (e.g. `['azienda_id' => 3]`); `$chain` lists
 * the binding ids already traversed when a flow emits a new event, so a rule
 * never re-triggers itself.
 *
 * @api
 */
final readonly class TriggerEvent
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $scope
     * @param  list<string>  $chain
     */
    public function __construct(
        public string $type,
        public array $payload,
        public string $dedupKey,
        public array $scope = [],
        public array $chain = [],
    ) {
        if (trim($type) === '') {
            throw new InvalidArgumentException('A trigger event needs a non-empty type.');
        }

        if (trim($dedupKey) === '') {
            throw new InvalidArgumentException(sprintf('Trigger event [%s] needs a non-empty dedup key.', $type));
        }

        self::assertChain($type, $chain);
    }

    /**
     * Runtime check: the list<string> PHPDoc is not enforced by PHP.
     *
     * @param  array<mixed>  $chain
     */
    private static function assertChain(string $type, array $chain): void
    {
        if (! array_is_list($chain) || array_filter($chain, static fn (mixed $id): bool => ! is_string($id)) !== []) {
            throw new InvalidArgumentException(sprintf('Trigger event [%s] chain must be a list of binding ids.', $type));
        }
    }
}

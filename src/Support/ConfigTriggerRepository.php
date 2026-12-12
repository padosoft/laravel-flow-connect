<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\TriggerBinding;

/**
 * Standalone default: bindings from `laravel-flow-connect.bindings`,
 * `[type => list<array{id, definition, version?, config?, metadata?}>]`.
 * $scope is ignored. A malformed entry is skipped with a warning.
 */
final class ConfigTriggerRepository implements TriggerRepository
{
    public function __construct(private readonly ConfigRepository $config) {}

    public function bindingsFor(string $triggerType, array $scope = []): iterable
    {
        $all = $this->config->get('laravel-flow-connect.bindings', []);
        $entries = is_array($all) && is_array($all[$triggerType] ?? null) ? $all[$triggerType] : [];
        $bindings = [];

        foreach ($entries as $index => $entry) {
            $binding = $this->toBinding($entry);

            if ($binding === null) {
                Log::warning('laravel-flow-connect: skipping malformed trigger binding.', ['type' => $triggerType, 'index' => $index]);

                continue;
            }

            $bindings[] = $binding;
        }

        return $bindings;
    }

    private function toBinding(mixed $entry): ?TriggerBinding
    {
        if (! is_array($entry)) {
            return null;
        }

        $id = $entry['id'] ?? null;
        $definition = $entry['definition'] ?? null;
        $version = $entry['version'] ?? null;
        $config = $entry['config'] ?? [];
        $metadata = $entry['metadata'] ?? [];

        if (! is_string($id) || (! is_string($definition) && ! is_int($definition))
            || ($version !== null && ! is_int($version)) || ! is_array($config) || ! is_array($metadata)) {
            return null;
        }

        try {
            /** @var array<string, mixed> $config */
            /** @var array<string, scalar|array<mixed>|null> $metadata */
            return new TriggerBinding($id, $definition, $version, $config, $metadata);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

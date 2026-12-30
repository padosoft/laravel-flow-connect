<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Closure;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;

/**
 * Restores a static tenant and deliberately leaves ArrayTenantStamp alone,
 * so TriggerContext's own finally is what must put the stamp back.
 */
final class LeakyStampResolver implements ExecutionContextResolver
{
    public static ?string $tenant = null;

    public function capture(): array
    {
        return self::$tenant === null ? [] : ['tenant' => self::$tenant];
    }

    public function restore(array $context, Closure $callback): mixed
    {
        $previous = self::$tenant;
        $tenant = $context['tenant'] ?? null;
        self::$tenant = is_string($tenant) ? $tenant : null;

        try {
            return $callback();
        } finally {
            self::$tenant = $previous;
        }
    }
}

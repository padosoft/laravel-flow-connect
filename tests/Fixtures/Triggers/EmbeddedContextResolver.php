<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Closure;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;

/**
 * Tenant-aware resolver for embedded-mode tests: restore() enters the tenant
 * and copies it onto ArrayTenantStamp before any query.
 */
final class EmbeddedContextResolver implements ExecutionContextResolver
{
    public static ?string $tenant = null;

    public function __construct(private readonly TenantStamp $stamp) {}

    public function capture(): array
    {
        return self::$tenant === null ? [] : ['tenant' => self::$tenant];
    }

    public function restore(array $context, Closure $callback): mixed
    {
        $previous = self::$tenant;
        $previousStamp = $this->stamp instanceof ArrayTenantStamp ? $this->stamp->tenantId() : null;
        $tenant = $context['tenant'] ?? null;
        self::$tenant = is_string($tenant) ? $tenant : null;

        if ($this->stamp instanceof ArrayTenantStamp) {
            $this->stamp->setTenantId(self::$tenant);
        }

        try {
            return $callback();
        } finally {
            self::$tenant = $previous;

            if ($this->stamp instanceof ArrayTenantStamp) {
                $this->stamp->setTenantId($previousStamp);
            }
        }
    }
}

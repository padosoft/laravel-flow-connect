<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Closure;
use Illuminate\Contracts\Container\Container;
use Padosoft\LaravelFlow\Context\NullContextResolver;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;

/**
 * Restores the host execution context (the tenant) before a trigger starts a
 * run, and copies that tenant onto core's {@see TenantStamp} so embedded-mode
 * rows and idempotency lookups are scoped to the same tenant.
 *
 * An empty context leaves the tenant already active in this process unchanged
 * (an HTTP request, a host middleware) and still copies it onto the stamp.
 *
 * @internal
 */
final class TriggerContext
{
    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @template T
     *
     * @param  array<string, mixed>  $context
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(array $context, Closure $callback): mixed
    {
        if ($context === []) {
            $this->activateStamp($this->resolver()->capture());

            return $callback();
        }

        return $this->resolver()->restore($context, function () use ($context, $callback): mixed {
            $this->activateStamp($context);

            return $callback();
        });
    }

    private function resolver(): ExecutionContextResolver
    {
        if ($this->container->bound(ExecutionContextResolver::class)) {
            return $this->container->make(ExecutionContextResolver::class);
        }

        return new NullContextResolver;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function activateStamp(array $context): void
    {
        if (! $this->container->bound(TenantStamp::class)) {
            return;
        }

        $stamp = $this->container->make(TenantStamp::class);

        if (! $stamp instanceof ArrayTenantStamp) {
            return;
        }

        foreach (['tenant', 'org_id', $stamp->tenantKey()] as $key) {
            if (isset($context[$key]) && is_string($context[$key]) && $context[$key] !== '') {
                $stamp->setTenantId($context[$key]);

                return;
            }
        }
    }

    /**
     * A config `context` value: omitted / empty → no restore; a non-array is invalid.
     *
     * @return array<string, mixed>|false|null null = omitted, false = invalid
     */
    public static function fromConfig(mixed $value): array|false|null
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            return false;
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}

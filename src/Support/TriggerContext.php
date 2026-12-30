<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Padosoft\LaravelFlow\Context\NullContextResolver;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;

/**
 * Restores the host execution context (the tenant) before a trigger starts a
 * run, and copies that tenant onto core's {@see TenantStamp} so embedded-mode
 * rows and idempotency lookups are scoped to the same tenant.
 *
 * The previous {@see ArrayTenantStamp} value is always restored in a
 * `finally`, even when the host resolver does not clear it. In embedded mode
 * an explicit context must name exactly one tenant string; `tenant`, `org_id`
 * and the configured tenant key must not disagree. The previous tenant is
 * never reused as a fallback for an invalid explicit context.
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
        $stamp = $this->arrayStamp();
        $previous = $stamp?->tenantId();

        try {
            if ($context === []) {
                $this->activateStamp($this->resolver()->capture());

                return $callback();
            }

            $tenant = EmbeddedScheduleGuard::isEmbedded($this->config())
                ? $this->requireTenant($context)
                : $this->optionalTenant($context);

            return $this->resolver()->restore($context, function () use ($tenant, $callback): mixed {
                if ($tenant !== null) {
                    $this->arrayStamp()?->setTenantId($tenant);
                } else {
                    $this->activateStamp($this->resolver()->capture());
                }

                return $callback();
            });
        } finally {
            $stamp?->setTenantId($previous);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function activateStamp(array $context): void
    {
        $tenant = $this->optionalTenant($context);

        if ($tenant !== null) {
            $this->arrayStamp()?->setTenantId($tenant);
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

    /**
     * @param  array<string, mixed>  $context
     */
    public function requireTenant(array $context): string
    {
        $tenant = $this->tenantFromContext($context, required: true);

        if ($tenant === null) {
            throw new InvalidArgumentException('An embedded trigger context needs a non-empty tenant string.');
        }

        return $tenant;
    }

    private function resolver(): ExecutionContextResolver
    {
        if ($this->container->bound(ExecutionContextResolver::class)) {
            return $this->container->make(ExecutionContextResolver::class);
        }

        return new NullContextResolver;
    }

    private function arrayStamp(): ?ArrayTenantStamp
    {
        if (! $this->container->bound(TenantStamp::class)) {
            return null;
        }

        $stamp = $this->container->make(TenantStamp::class);

        return $stamp instanceof ArrayTenantStamp ? $stamp : null;
    }

    private function config(): ?ConfigRepository
    {
        return $this->container->bound(ConfigRepository::class)
            ? $this->container->make(ConfigRepository::class)
            : null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function optionalTenant(array $context): ?string
    {
        return $this->tenantFromContext($context, required: false);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function tenantFromContext(array $context, bool $required): ?string
    {
        $tenantKey = 'org_id';
        $config = $this->config();

        if ($config !== null) {
            $configured = $config->get('laravel-flow.persistence.tenant_key', 'org_id');
            $tenantKey = is_string($configured) && $configured !== '' ? $configured : 'org_id';
        }

        $stamp = $this->arrayStamp();

        if ($stamp !== null) {
            $tenantKey = $stamp->tenantKey();
        }

        $keys = array_values(array_unique(['tenant', 'org_id', $tenantKey]));
        $found = [];

        foreach ($keys as $key) {
            if (! array_key_exists($key, $context)) {
                continue;
            }

            $value = $context[$key];

            if (! is_string($value) || $value === '') {
                if ($required) {
                    throw new InvalidArgumentException(sprintf('Embedded trigger context key [%s] must be a non-empty tenant string.', $key));
                }

                continue;
            }

            $found[$value] = true;
        }

        if (count($found) > 1) {
            throw new InvalidArgumentException('Embedded trigger context names more than one tenant.');
        }

        if ($found === []) {
            if ($required) {
                throw new InvalidArgumentException('An embedded trigger context needs a non-empty tenant string.');
            }

            return null;
        }

        return array_key_first($found);
    }
}

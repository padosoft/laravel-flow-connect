<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use Closure;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;

/**
 * Captures two tenant keys that disagree. Owned mode must not inspect this.
 */
final class ConflictingCaptureResolver implements ExecutionContextResolver
{
    public function capture(): array
    {
        return ['tenant' => 'a', 'org_id' => 'b'];
    }

    public function restore(array $context, Closure $callback): mixed
    {
        return $callback();
    }
}

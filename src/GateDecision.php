<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect;

use InvalidArgumentException;

/**
 * The host's answer for one binding and one event: start it, skip it (with a
 * reason that ends up in the {@see DispatchReport}), or ask again later.
 *
 * @api
 */
final readonly class GateDecision
{
    public const ALLOW = 'allow';

    public const SKIP = 'skip';

    public const DEFER = 'defer';

    private function __construct(
        public string $outcome,
        public ?string $reason,
        public int $deferSeconds,
    ) {}

    public static function allow(): self
    {
        return new self(self::ALLOW, null, 0);
    }

    public static function skip(string $reason): self
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A skipped binding needs a reason.');
        }

        return new self(self::SKIP, $reason, 0);
    }

    public static function defer(int $seconds): self
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException(sprintf('A deferred binding needs a positive delay, got %d seconds.', $seconds));
        }

        return new self(self::DEFER, null, $seconds);
    }

    public function allowed(): bool
    {
        return $this->outcome === self::ALLOW;
    }
}

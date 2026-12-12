<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Contract;

use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\DispatchReport;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\Support\ScopedRateLimiter;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerDispatcher;
use Padosoft\LaravelFlowConnect\TriggerEvent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;

/**
 * Pins the 2.0 public surface agreed with the host (CONTRATTI-PACCHETTI §2
 * and its clarifications). A failure here is a breaking change.
 */
final class ConnectV2ContractTest extends TestCase
{
    /**
     * "name:type" for every parameter plus ":return" => type.
     *
     * @return array<string, string>
     */
    private function signature(string $class, string $method): array
    {
        $reflection = new ReflectionMethod($class, $method);
        $signature = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $this->typeName($parameter->getType());
            $default = $parameter->isDefaultValueAvailable() ? ' = '.json_encode($parameter->getDefaultValue()) : '';
            $signature[$parameter->getName()] = $type.$default;
        }

        $signature[':return'] = $this->typeName($reflection->getReturnType());

        return $signature;
    }

    private function typeName(mixed $type): string
    {
        if ($type instanceof ReflectionUnionType) {
            $names = array_map(fn ($t): string => $this->typeName($t), $type->getTypes());
            sort($names);

            return implode('|', $names);
        }

        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();

            return ($type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? '?' : '').$name;
        }

        return '';
    }

    public function test_connect_v2_surface_matches_the_contract(): void
    {
        $this->assertSame(
            ['id' => 'string', 'definitionId' => 'int|string', 'version' => '?int', 'config' => 'array', 'metadata' => 'array = []', ':return' => ''],
            $this->signature(TriggerBinding::class, '__construct'),
        );
        $this->assertSame(
            ['type' => 'string', 'payload' => 'array', 'dedupKey' => 'string', 'scope' => 'array = []', 'chain' => 'array = []', ':return' => ''],
            $this->signature(TriggerEvent::class, '__construct'),
        );

        foreach ([TriggerBinding::class, TriggerEvent::class, GateDecision::class, DispatchReport::class] as $class) {
            $reflection = new ReflectionClass($class);
            $this->assertTrue($reflection->isFinal(), $class.' is final');
            $this->assertTrue($reflection->isReadOnly(), $class.' is readonly');
        }

        $this->assertTrue(interface_exists(TriggerRepository::class));
        $this->assertSame(
            ['triggerType' => 'string', 'scope' => 'array = []', ':return' => 'iterable'],
            $this->signature(TriggerRepository::class, 'bindingsFor'),
        );

        $this->assertTrue(interface_exists(TriggerGate::class));
        $this->assertSame(
            ['binding' => TriggerBinding::class, 'event' => TriggerEvent::class, ':return' => GateDecision::class],
            $this->signature(TriggerGate::class, 'allows'),
        );

        $this->assertTrue(interface_exists(DedupStore::class));
        $this->assertSame(
            ['binding' => TriggerBinding::class, 'event' => TriggerEvent::class, ':return' => '?string'],
            $this->signature(DedupStore::class, 'claim'),
        );
        $this->assertSame(['claimId' => 'string', ':return' => 'void'], $this->signature(DedupStore::class, 'release'));

        $this->assertSame(['reason' => 'string', ':return' => GateDecision::class], $this->signature(GateDecision::class, 'skip'));
        $this->assertSame(['seconds' => 'int', ':return' => GateDecision::class], $this->signature(GateDecision::class, 'defer'));
        $this->assertSame([':return' => GateDecision::class], $this->signature(GateDecision::class, 'allow'));

        $this->assertSame(['event' => TriggerEvent::class, ':return' => DispatchReport::class], $this->signature(TriggerDispatcher::class, 'dispatch'));
        $this->assertSame(
            ['scope' => 'string', 'perSecond' => 'int', 'perMinute' => '?int = null', ':return' => 'int'],
            $this->signature(ScopedRateLimiter::class, 'attempt'),
        );
        $this->assertFalse((new ReflectionMethod(ScopedRateLimiter::class, 'attempt'))->isStatic());
    }

    public function test_dispatch_report_outcomes_match_the_contract(): void
    {
        $this->assertSame(
            ['dispatched', 'skipped', 'deferred', 'duplicate', 'failed'],
            [DispatchReport::DISPATCHED, DispatchReport::SKIPPED, DispatchReport::DEFERRED, DispatchReport::DUPLICATE, DispatchReport::FAILED],
        );
    }
}

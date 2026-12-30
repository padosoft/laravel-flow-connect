<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Mappers;

use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlowConnect\Contracts\EventInputMapper;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Events\OrderPlaced;

final class TenantRecordingEventMapper implements EventInputMapper
{
    public static ?string $tenantAtMap = null;

    public function __construct(private readonly TenantStamp $stamp) {}

    public function map(object $event): array
    {
        self::$tenantAtMap = $this->stamp->tenantId();
        assert($event instanceof OrderPlaced);

        return ['order_id' => $event->orderId];
    }
}

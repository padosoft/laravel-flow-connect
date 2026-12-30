<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Mappers;

use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlowConnect\Contracts\WebhookInputMapper;

final class TenantRecordingWebhookMapper implements WebhookInputMapper
{
    public static ?string $tenantAtMap = null;

    public function __construct(private readonly TenantStamp $stamp) {}

    public function map(array $payload): array
    {
        self::$tenantAtMap = $this->stamp->tenantId();

        return ['order_id' => $payload['order_id'] ?? null];
    }
}

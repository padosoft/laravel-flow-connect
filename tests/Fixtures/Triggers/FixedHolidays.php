<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers;

use DateTimeImmutable;
use Padosoft\LaravelFlowConnect\Contracts\HolidayProvider;

final class FixedHolidays implements HolidayProvider
{
    /**
     * @param  list<string>  $dates  Y-m-d
     */
    public function __construct(private readonly array $dates) {}

    public function isHoliday(DateTimeImmutable $localDate): bool
    {
        return in_array($localDate->format('Y-m-d'), $this->dates, true);
    }
}

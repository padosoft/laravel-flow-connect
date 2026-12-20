<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Contracts;

use DateTimeImmutable;

/**
 * Tells the calendar rules which local dates are not working days (national
 * and local holidays, company closures…). Weekends are handled by the rule
 * itself; the host only answers for the dates that are holidays.
 *
 * @api
 */
interface HolidayProvider
{
    /**
     * @param  DateTimeImmutable  $localDate  the calendar date in the rule's timezone (time part is not significant)
     */
    public function isHoliday(DateTimeImmutable $localDate): bool;
}

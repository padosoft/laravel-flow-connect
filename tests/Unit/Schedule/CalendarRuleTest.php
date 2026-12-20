<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Padosoft\LaravelFlowConnect\Schedule\CalendarRule;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\FixedHolidays;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarRuleTest extends TestCase
{
    private function utc(string $at): DateTimeImmutable
    {
        return new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }

    /**
     * @param  list<DateTimeImmutable>  $instants
     * @return list<string>
     */
    private function iso(array $instants): array
    {
        return array_map(static fn (DateTimeImmutable $i): string => $i->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i\Z'), $instants);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function rule(string $frequency, string $time = '08:30', string $tz = 'UTC', array $extra = []): CalendarRule
    {
        return CalendarRule::fromArray(['frequency' => $frequency, 'time' => $time, 'timezone' => $tz] + $extra);
    }

    public function test_daily_interval_is_open_at_from_and_closed_at_to(): void
    {
        $rule = $this->rule('daily');

        $found = $rule->occurrencesBetween($this->utc('2026-01-01 08:30'), $this->utc('2026-01-04 08:30'));

        $this->assertSame(['2026-01-02T08:30Z', '2026-01-03T08:30Z', '2026-01-04T08:30Z'], $this->iso($found));
        $this->assertSame([], $rule->occurrencesBetween($this->utc('2026-01-04 08:30'), $this->utc('2026-01-04 08:30')));
        $this->assertSame([], $rule->occurrencesBetween($this->utc('2026-01-05'), $this->utc('2026-01-04')));
    }

    public function test_weekdays_use_iso_days(): void
    {
        $rule = $this->rule('weekdays', '09:00', 'UTC', ['days' => [7, 1]]);

        // 2026-01-04 is a Sunday, 2026-01-05 a Monday
        $found = $rule->occurrencesBetween($this->utc('2026-01-03'), $this->utc('2026-01-12'));

        $this->assertSame(['2026-01-04T09:00Z', '2026-01-05T09:00Z', '2026-01-11T09:00Z'], $this->iso($found));
        $this->assertSame([1, 7], $rule->days);
    }

    public function test_monthday_falls_on_the_last_day_of_short_months(): void
    {
        $rule = $this->rule('monthday', '06:00', 'UTC', ['day_of_month' => 31]);

        $found = $rule->occurrencesBetween($this->utc('2026-01-01'), $this->utc('2026-07-01'));

        $this->assertSame([
            '2026-01-31T06:00Z', '2026-02-28T06:00Z', '2026-03-31T06:00Z',
            '2026-04-30T06:00Z', '2026-05-31T06:00Z', '2026-06-30T06:00Z',
        ], $this->iso($found));
    }

    public function test_monthday_29_in_february_depends_on_leap_year(): void
    {
        $rule = $this->rule('monthday', '06:00', 'UTC', ['day_of_month' => 29]);

        $this->assertSame(['2026-02-28T06:00Z'], $this->iso($rule->occurrencesBetween($this->utc('2026-02-01'), $this->utc('2026-03-01'))));
        $this->assertSame(['2028-02-29T06:00Z'], $this->iso($rule->occurrencesBetween($this->utc('2028-02-01'), $this->utc('2028-03-01'))));
    }

    public function test_last_business_day_skips_weekends(): void
    {
        $rule = $this->rule('last_business_day', '17:00');

        // Jan 31 2026 is a Saturday, Mar 31 a Tuesday, May 31 a Sunday
        $found = $rule->occurrencesBetween($this->utc('2026-01-01'), $this->utc('2026-06-01'));

        $this->assertSame([
            '2026-01-30T17:00Z', '2026-02-27T17:00Z', '2026-03-31T17:00Z',
            '2026-04-30T17:00Z', '2026-05-29T17:00Z',
        ], $this->iso($found));
    }

    public function test_last_business_day_skips_holidays_when_a_provider_is_given(): void
    {
        $rule = $this->rule('last_business_day', '17:00');
        $holidays = new FixedHolidays(['2026-01-30', '2026-03-31', '2026-03-30']);

        $jan = $rule->occurrencesBetween($this->utc('2026-01-01'), $this->utc('2026-02-01'), $holidays);
        $mar = $rule->occurrencesBetween($this->utc('2026-03-01'), $this->utc('2026-04-01'), $holidays);
        $without = $rule->occurrencesBetween($this->utc('2026-03-01'), $this->utc('2026-04-01'));

        $this->assertSame(['2026-01-29T17:00Z'], $this->iso($jan));
        $this->assertSame(['2026-03-27T17:00Z'], $this->iso($mar));
        $this->assertSame(['2026-03-31T17:00Z'], $this->iso($without));
    }

    public function test_spring_forward_gap_fires_at_the_first_valid_instant(): void
    {
        $rule = $this->rule('daily', '02:30', 'Europe/Rome');

        $found = $rule->occurrencesBetween($this->utc('2026-03-27 12:00'), $this->utc('2026-03-31 12:00'));

        // 28/3 CET (+1) → 01:30Z; 29/3 02:30 does not exist → transition 03:00 CEST = 01:00Z; 30/3 CEST (+2) → 00:30Z
        $this->assertSame(['2026-03-28T01:30Z', '2026-03-29T01:00Z', '2026-03-30T00:30Z', '2026-03-31T00:30Z'], $this->iso($found));
    }

    public function test_times_outside_the_gap_keep_their_local_hour_across_the_change(): void
    {
        $rule = $this->rule('daily', '12:00', 'Europe/Rome');

        $found = $rule->occurrencesBetween($this->utc('2026-03-27 12:00'), $this->utc('2026-03-30 12:00'));

        $this->assertSame(['2026-03-28T11:00Z', '2026-03-29T10:00Z', '2026-03-30T10:00Z'], $this->iso($found));
    }

    public function test_fall_back_overlap_fires_once_on_the_first_occurrence(): void
    {
        $rule = $this->rule('daily', '02:30', 'Europe/Rome');

        $found = $rule->occurrencesBetween($this->utc('2026-10-24 12:00'), $this->utc('2026-10-27 12:00'));

        // 25/10 02:30 happens twice (CEST then CET): only the first, 00:30Z
        $this->assertSame(['2026-10-25T00:30Z', '2026-10-26T01:30Z', '2026-10-27T01:30Z'], $this->iso($found));
        $this->assertCount(1, $rule->occurrencesBetween($this->utc('2026-10-25 00:00'), $this->utc('2026-10-25 23:00')));
    }

    public function test_different_timezones_give_different_instants(): void
    {
        $day = [$this->utc('2026-01-14 00:00'), $this->utc('2026-01-15 00:00')];

        $ny = $this->rule('daily', '08:00', 'America/New_York')->occurrencesBetween(...$day);
        $tokyo = $this->rule('daily', '08:00', 'Asia/Tokyo')->occurrencesBetween(...$day);
        $utc = $this->rule('daily', '08:00')->occurrencesBetween(...$day);

        $this->assertSame(['2026-01-14T13:00Z'], $this->iso($ny));
        $this->assertSame(['2026-01-14T23:00Z'], $this->iso($tokyo));
        $this->assertSame(['2026-01-14T08:00Z'], $this->iso($utc));
    }

    public function test_local_day_boundaries_use_the_rule_timezone(): void
    {
        // 23:30 in Tokyo on the 14th is 14:30Z on the 14th; the weekday is the Tokyo one (Wednesday)
        $rule = $this->rule('weekdays', '23:30', 'Asia/Tokyo', ['days' => [3]]);

        $found = $rule->occurrencesBetween($this->utc('2026-01-13 00:00'), $this->utc('2026-01-16 00:00'));

        $this->assertSame(['2026-01-14T14:30Z'], $this->iso($found));
    }

    public function test_next_occurrences(): void
    {
        $rule = $this->rule('weekdays', '09:00', 'Europe/Rome', ['days' => [1]]);

        $next = $rule->nextOccurrences($this->utc('2026-03-02 08:00'), 3);

        // Mondays 9, 16, 23 March at 09:00 CET = 08:00Z — strictly after 08:00Z of the 2nd; DST starts on the 29th
        $this->assertSame(['2026-03-09T08:00Z', '2026-03-16T08:00Z', '2026-03-23T08:00Z'], $this->iso($next));
        $this->assertCount(50, $this->rule('daily')->nextOccurrences($this->utc('2026-01-01'), 500));
        $this->assertSame([], $this->rule('daily')->nextOccurrences($this->utc('2026-01-01'), 0));
    }

    public function test_next_occurrences_of_a_rare_rule(): void
    {
        $rule = $this->rule('monthday', '06:00', 'UTC', ['day_of_month' => 31]);

        $this->assertCount(50, $rule->nextOccurrences($this->utc('2026-01-01'), 50));
    }

    public function test_to_array_and_round_trip(): void
    {
        $rule = $this->rule('monthday', '07:15', 'Europe/Rome', ['day_of_month' => 5]);

        $this->assertSame(['frequency' => 'monthday', 'days' => [], 'day_of_month' => 5, 'time' => '07:15', 'timezone' => 'Europe/Rome'], $rule->toArray());
        $this->assertEquals($rule, CalendarRule::fromArray($rule->toArray()));
        $this->assertSame('UTC', CalendarRule::fromArray(['frequency' => 'daily', 'time' => '00:00'])->timezone);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function invalidRules(): iterable
    {
        yield 'empty' => [[], ['frequency', 'time']];
        yield 'unknown frequency' => [['frequency' => 'hourly', 'time' => '08:00'], ['frequency']];
        yield 'weekdays without days' => [['frequency' => 'weekdays', 'time' => '08:00'], ['days']];
        yield 'weekdays bad day' => [['frequency' => 'weekdays', 'days' => [0], 'time' => '08:00'], ['days']];
        yield 'weekdays duplicate' => [['frequency' => 'weekdays', 'days' => [1, 1], 'time' => '08:00'], ['days']];
        yield 'monthday missing' => [['frequency' => 'monthday', 'time' => '08:00'], ['day_of_month']];
        yield 'monthday 32' => [['frequency' => 'monthday', 'day_of_month' => 32, 'time' => '08:00'], ['day_of_month']];
        yield 'time 24:00' => [['frequency' => 'daily', 'time' => '24:00'], ['time']];
        yield 'time no zero' => [['frequency' => 'daily', 'time' => '8:00'], ['time']];
        yield 'bad timezone' => [['frequency' => 'daily', 'time' => '08:00', 'timezone' => 'Mars/Base'], ['timezone']];
        yield 'timezone abbreviation' => [['frequency' => 'daily', 'time' => '08:00', 'timezone' => 'EST'], ['timezone']];
        yield 'everything wrong' => [['frequency' => 1, 'time' => 800, 'timezone' => 3], ['frequency', 'time', 'timezone']];
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  list<string>  $codes
     */
    #[DataProvider('invalidRules')]
    public function test_invalid_rules_report_codes_and_throw(array $rule, array $codes): void
    {
        $this->assertSame($codes, CalendarRule::errorsFor($rule));

        $this->expectException(InvalidArgumentException::class);
        CalendarRule::fromArray($rule);
    }

    public function test_valid_rule_has_no_errors_and_ignores_irrelevant_fields(): void
    {
        $this->assertSame([], CalendarRule::errorsFor(['frequency' => 'daily', 'time' => '08:00', 'days' => 'x', 'day_of_month' => 99]));
    }

    public function test_an_absurdly_long_interval_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->rule('daily')->occurrencesBetween($this->utc('2000-01-01'), $this->utc('2026-01-01'));
    }
}

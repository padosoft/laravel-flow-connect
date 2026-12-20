<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Padosoft\LaravelFlowConnect\Contracts\HolidayProvider;

/**
 * "Every weekday at 08:30", "on the 31st at 06:00", "last business day at
 * 17:00" — a calendar rule stored by the host as plain data and evaluated in
 * the rule's own timezone, daylight saving time included.
 *
 * Shape (`fromArray()` / `toArray()`):
 *
 *  - `frequency`: `daily` | `weekdays` | `monthday` | `last_business_day`;
 *  - `days`: ISO weekdays (1 = Monday … 7 = Sunday), at least one, unique —
 *    required by `weekdays` only;
 *  - `day_of_month`: 1..31 — required by `monthday` only; in shorter months
 *    the rule falls on the last day of the month;
 *  - `time`: `HH:MM`, 24 hours, local time of the rule;
 *  - `timezone`: IANA identifier (default `UTC`).
 *
 * `last_business_day` is the last Monday–Friday of the month that is not a
 * holiday for the given {@see HolidayProvider} (none given: no holidays).
 *
 * A local time that does not exist (spring-forward gap) fires at the first
 * valid instant after the gap; an ambiguous one (fall-back overlap) fires on
 * its first occurrence only.
 *
 * @api
 */
final readonly class CalendarRule
{
    public const DAILY = 'daily';

    public const WEEKDAYS = 'weekdays';

    public const MONTHDAY = 'monthday';

    public const LAST_BUSINESS_DAY = 'last_business_day';

    public const FREQUENCIES = [self::DAILY, self::WEEKDAYS, self::MONTHDAY, self::LAST_BUSINESS_DAY];

    /** Longest span `occurrencesBetween()` / `nextOccurrences()` will scan. */
    public const MAX_SPAN_DAYS = 4400;

    public const MAX_NEXT = 50;

    /**
     * @param  list<int>  $days
     */
    private function __construct(
        public string $frequency,
        public array $days,
        public ?int $dayOfMonth,
        public string $time,
        public string $timezone,
    ) {}

    /**
     * @param  array<array-key, mixed>  $rule
     *
     * @throws InvalidArgumentException when the rule is not valid (message lists the error codes)
     */
    public static function fromArray(array $rule): self
    {
        $errors = self::errorsFor($rule);

        if ($errors !== []) {
            throw new InvalidArgumentException('Invalid calendar rule: '.implode(', ', $errors).'.');
        }

        $frequency = (string) $rule['frequency'];
        $days = [];

        if ($frequency === self::WEEKDAYS) {
            /** @var list<int> $rawDays */
            $rawDays = array_values((array) $rule['days']);
            $days = $rawDays;
            sort($days);
        }

        return new self(
            $frequency,
            $days,
            $frequency === self::MONTHDAY ? (int) $rule['day_of_month'] : null,
            (string) $rule['time'],
            self::timezoneOf($rule),
        );
    }

    /**
     * Error codes of an invalid rule (empty list = valid): `frequency`,
     * `days`, `day_of_month`, `time`, `timezone`.
     *
     * @param  array<array-key, mixed>  $rule
     * @return list<string>
     */
    public static function errorsFor(array $rule): array
    {
        $errors = [];
        $frequency = $rule['frequency'] ?? null;

        if (! is_string($frequency) || ! in_array($frequency, self::FREQUENCIES, true)) {
            $errors[] = 'frequency';
        }

        if ($frequency === self::WEEKDAYS && ! self::validDays($rule['days'] ?? null)) {
            $errors[] = 'days';
        }

        if ($frequency === self::MONTHDAY) {
            $dom = $rule['day_of_month'] ?? null;

            if (! is_int($dom) || $dom < 1 || $dom > 31) {
                $errors[] = 'day_of_month';
            }
        }

        $time = $rule['time'] ?? null;

        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $errors[] = 'time';
        }

        if (array_key_exists('timezone', $rule) && $rule['timezone'] !== null
            && (! is_string($rule['timezone']) || ! self::knownTimezone($rule['timezone']))) {
            $errors[] = 'timezone';
        }

        return $errors;
    }

    /**
     * @return array{frequency: string, days: list<int>, day_of_month: int|null, time: string, timezone: string}
     */
    public function toArray(): array
    {
        return [
            'frequency' => $this->frequency,
            'days' => $this->days,
            'day_of_month' => $this->dayOfMonth,
            'time' => $this->time,
            'timezone' => $this->timezone,
        ];
    }

    /**
     * Occurrences in the half-open interval `(from, to]`, as UTC instants,
     * in chronological order.
     *
     * @return list<DateTimeImmutable>
     *
     * @throws InvalidArgumentException when the interval is longer than {@see self::MAX_SPAN_DAYS} days
     */
    public function occurrencesBetween(DateTimeImmutable $from, DateTimeImmutable $to, ?HolidayProvider $holidays = null): array
    {
        if ($to <= $from) {
            return [];
        }

        if ($to->getTimestamp() - $from->getTimestamp() > self::MAX_SPAN_DAYS * 86400) {
            throw new InvalidArgumentException(sprintf('The interval is longer than %d days.', self::MAX_SPAN_DAYS));
        }

        $tz = new DateTimeZone($this->timezone);
        $cursor = $from->setTimezone($tz)->setTime(12, 0)->modify('-1 day');
        $end = $to->setTimezone($tz)->setTime(12, 0)->modify('+1 day');
        $found = [];
        $lastBusiness = [];

        while ($cursor <= $end) {
            if ($this->matches($cursor, $holidays, $lastBusiness)) {
                $instant = $this->instantOn($cursor, $tz);

                if ($instant > $from && $instant <= $to) {
                    $found[] = $instant;
                }
            }

            $cursor = $cursor->modify('+1 day');
        }

        usort($found, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);

        return $found;
    }

    /**
     * The next `$count` occurrences strictly after `$after` (at most
     * {@see self::MAX_NEXT}), as UTC instants.
     *
     * @return list<DateTimeImmutable>
     */
    public function nextOccurrences(DateTimeImmutable $after, int $count, ?HolidayProvider $holidays = null): array
    {
        $count = min(max($count, 0), self::MAX_NEXT);

        if ($count === 0) {
            return [];
        }

        $tz = new DateTimeZone($this->timezone);
        $cursor = $after->setTimezone($tz)->setTime(12, 0)->modify('-1 day');
        $found = [];
        $lastBusiness = [];

        for ($i = 0; $i < self::MAX_SPAN_DAYS && count($found) < $count; $i++) {
            if ($this->matches($cursor, $holidays, $lastBusiness)) {
                $instant = $this->instantOn($cursor, $tz);

                if ($instant > $after) {
                    $found[] = $instant;
                }
            }

            $cursor = $cursor->modify('+1 day');
        }

        return $found;
    }

    /**
     * @param  array<string, string>  $lastBusiness  per-month cache (Y-m => Y-m-d)
     */
    private function matches(DateTimeImmutable $day, ?HolidayProvider $holidays, array &$lastBusiness): bool
    {
        return match ($this->frequency) {
            self::DAILY => true,
            self::WEEKDAYS => in_array((int) $day->format('N'), $this->days, true),
            self::MONTHDAY => (int) $day->format('j') === min((int) $this->dayOfMonth, (int) $day->format('t')),
            default => $day->format('Y-m-d') === ($lastBusiness[$day->format('Y-m')] ??= $this->lastBusinessDay($day, $holidays)),
        };
    }

    private function lastBusinessDay(DateTimeImmutable $inMonth, ?HolidayProvider $holidays): string
    {
        $day = $inMonth->modify('last day of this month');

        for ($i = 0; $i < 31; $i++) {
            if ((int) $day->format('N') < 6 && ! ($holidays?->isHoliday($day->setTime(0, 0)) ?? false)) {
                break;
            }

            $day = $day->modify('-1 day');
        }

        return $day->format('Y-m-d');
    }

    /**
     * The UTC instant of the rule's local time on the given local day.
     */
    private function instantOn(DateTimeImmutable $day, DateTimeZone $tz): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $local = new DateTimeImmutable($day->format('Y-m-d').' '.$this->time.':00', $tz);
        // The wall-clock reading as if it were UTC; subtracting a UTC offset gives the instant.
        $wall = (new DateTimeImmutable($day->format('Y-m-d').' '.$this->time.':00', $utc))->getTimestamp();
        $approx = $local->getTimestamp();
        $candidates = [];

        // Try the offsets in force a day before and a day after: an ambiguous
        // (fall-back) time is valid under both, a missing one under neither.
        foreach ([$approx - 86400, $approx + 86400] as $probe) {
            $offset = $tz->getOffset(new DateTimeImmutable('@'.$probe));
            $candidate = $wall - $offset;

            if ($tz->getOffset(new DateTimeImmutable('@'.$candidate)) === $offset) {
                $candidates[$candidate] = true;
            }
        }

        if ($candidates !== []) {
            return (new DateTimeImmutable('@'.min(array_keys($candidates))))->setTimezone($utc);
        }

        // Spring-forward gap: fire at the transition itself, the first valid instant after it.
        $transition = null;

        foreach (array_slice($tz->getTransitions($approx - 86400, $approx + 86400), 1) as $t) {
            if ($t['ts'] <= $approx) {
                $transition = $t['ts'];
            }
        }

        return (new DateTimeImmutable('@'.($transition ?? $approx)))->setTimezone($utc);
    }

    private static function validDays(mixed $days): bool
    {
        if (! is_array($days) || $days === [] || ! array_is_list($days) || count($days) > 7) {
            return false;
        }

        foreach ($days as $day) {
            if (! is_int($day) || $day < 1 || $day > 7) {
                return false;
            }
        }

        return count(array_unique($days)) === count($days);
    }

    /**
     * @param  array<array-key, mixed>  $rule
     */
    private static function timezoneOf(array $rule): string
    {
        $tz = $rule['timezone'] ?? null;

        return is_string($tz) ? $tz : 'UTC';
    }

    private static function knownTimezone(string $timezone): bool
    {
        static $known = null;

        $known ??= array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL));

        return isset($known[$timezone]);
    }
}

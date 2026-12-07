<?php

/**
 * Recurrence Rule
 *
 * Expands an iCalendar RRULE (RFC 5545, section 3.3.10) into the starts of
 * its occurrences. All parts of the rule are supported: every FREQ, INTERVAL,
 * COUNT, UNTIL, BYSECOND, BYMINUTE, BYHOUR, BYDAY (with ordinals such as
 * "+4MO" or "-1FR"), BYMONTHDAY, BYYEARDAY, BYWEEKNO, BYMONTH, BYSETPOS and
 * WKST.
 *
 * The rule is applied to the wall-clock time in the time zone of DTSTART, so
 * "every Thursday 18:00 Europe/Berlin" stays at 18:00 across daylight saving
 * time. DTSTART always counts as the first occurrence (and towards COUNT),
 * as RFC 5545 says, even if it does not match the rule itself.
 *
 * @package GS\MMH\Signage
 */
final class RecurrenceRule
{
    public const FREQUENCIES = ['YEARLY', 'MONTHLY', 'WEEKLY', 'DAILY', 'HOURLY', 'MINUTELY', 'SECONDLY'];

    /** RFC weekday => ISO-8601 day number (1 = Monday) */
    public const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    /**
     * Upper bound for the periods (years, months, … seconds) looked at, so a
     * rule that never matches (e.g. BYMONTHDAY=30;BYMONTH=2) cannot loop forever
     */
    public const MAX_PERIODS = 50000;

    /**
     * Upper bound for the occurrences returned
     */
    public const MAX_OCCURRENCES = 5000;

    /**
     * The parts of a rule, or null if it is not valid (no or unknown FREQ,
     * or a BY part without a single valid value). Values out of range are
     * left out, like most calendar programs do.
     *
     * @return array{
     *   freq: string, interval: int, count: ?int, until: ?string, wkst: int,
     *   bysecond: int[], byminute: int[], byhour: int[], byday: array<int, array{0: int, 1: int}>,
     *   bymonthday: int[], byyearday: int[], byweekno: int[], bymonth: int[], bysetpos: int[]
     * }|null
     */
    public static function parse(string $rrule): ?array
    {
        $rrule = preg_replace('/^RRULE:/i', '', trim($rrule)) ?? '';
        $parts = [];

        foreach (explode(';', $rrule) as $part) {
            if (str_contains($part, '=')) {
                [$key, $value] = explode('=', $part, 2);
                $parts[strtoupper(trim($key))] = strtoupper(trim($value));
            }
        }

        $freq = $parts['FREQ'] ?? '';

        if (!in_array($freq, self::FREQUENCIES, true)) {
            return null;
        }

        $rule = [
            'freq' => $freq,
            'interval' => max(1, (int) ($parts['INTERVAL'] ?? 1)),
            'count' => isset($parts['COUNT']) && (int) $parts['COUNT'] > 0 ? (int) $parts['COUNT'] : null,
            'until' => isset($parts['UNTIL']) && $parts['UNTIL'] !== '' ? $parts['UNTIL'] : null,
            'wkst' => self::WEEKDAYS[$parts['WKST'] ?? 'MO'] ?? 1,
        ];

        $ranges = [
            'bysecond' => [0, 60, false],
            'byminute' => [0, 59, false],
            'byhour' => [0, 23, false],
            'bymonthday' => [1, 31, true],
            'byyearday' => [1, 366, true],
            'byweekno' => [1, 53, true],
            'bymonth' => [1, 12, false],
            'bysetpos' => [1, 366, true],
        ];

        foreach ($ranges as $name => [$min, $max, $signed]) {
            $rule[$name] = [];
            $raw = $parts[strtoupper($name)] ?? null;

            if ($raw === null) {
                continue;
            }

            foreach (explode(',', $raw) as $value) {
                $value = trim($value);

                if (!preg_match('/^[+-]?\d+$/', $value)) {
                    continue;
                }

                $number = (int) $value;
                if (abs($number) >= $min && abs($number) <= $max && ($signed || $number >= 0)) {
                    $rule[$name][] = $number;
                }
            }

            if ($rule[$name] === []) {
                return null;
            }

            $rule[$name] = array_values(array_unique($rule[$name]));
        }

        $rule['byday'] = [];
        if (isset($parts['BYDAY'])) {
            foreach (explode(',', $parts['BYDAY']) as $value) {
                if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', trim($value), $match)) {
                    $ordinal = $match[1] !== '' ? (int) $match[1] : 0;

                    if (abs($ordinal) <= 53) {
                        $rule['byday'][] = [$ordinal, self::WEEKDAYS[$match[2]]];
                    }
                }
            }

            if ($rule['byday'] === []) {
                return null;
            }
        }

        return $rule;
    }

    /**
     * Starts of the occurrences that begin between $from and $to (both
     * inclusive), in the time zone of $start. $start is DTSTART.
     *
     * @param bool $dateOnly DTSTART is a date without time (all-day event)
     * @return DateTimeImmutable[]
     */
    public static function occurrences(
        string|array $rrule,
        DateTimeImmutable $start,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        bool $dateOnly = false,
    ): array {
        $rule = is_array($rrule) ? $rrule : self::parse($rrule);

        if ($rule === null || $to < $from) {
            return [];
        }

        $zone = $start->getTimezone();
        $utc = new DateTimeZone('UTC');
        // wall-clock time, calculated in UTC so that no DST gap or overlap interferes
        $base = new DateTimeImmutable($start->format($dateOnly ? 'Y-m-d 00:00:00' : 'Y-m-d H:i:s'), $utc);
        $rule = self::withDefaults($rule, $base);
        $isBeyondUntil = self::untilCheck($rule['until'], $zone, $dateOnly);

        $results = [];
        $count = 0;

        $accept = function (DateTimeImmutable $wallClock) use (
            &$results,
            &$count,
            $rule,
            $zone,
            $from,
            $to,
            $isBeyondUntil,
        ): bool {
            $real = new DateTimeImmutable($wallClock->format('Y-m-d H:i:s'), $zone);

            if ($isBeyondUntil($wallClock, $real) || $real > $to) {
                return false;
            }

            $count++;
            if ($rule['count'] !== null && $count > $rule['count']) {
                return false;
            }

            if ($real >= $from) {
                $results[] = $real;
            }

            return count($results) < self::MAX_OCCURRENCES;
        };

        // DTSTART is always the first occurrence
        if (!$accept($base)) {
            return $results;
        }

        $period = self::periodStart($rule, $base);

        // without COUNT the periods before $from need not be looked at
        if ($rule['count'] === null) {
            $fromWallClock = new DateTimeImmutable($from->setTimezone($zone)->format('Y-m-d H:i:s'), $utc);
            $period = self::skipTo($rule, $period, self::periodStart($rule, $fromWallClock));
        }

        $toWallClock = new DateTimeImmutable($to->setTimezone($zone)->format('Y-m-d H:i:s'), $utc);

        for ($i = 0; $i < self::MAX_PERIODS && $period <= $toWallClock; $i++) {
            foreach (self::candidates($rule, $period, $base, $dateOnly) as $candidate) {
                if ($candidate <= $base) {
                    continue;
                }

                if (!$accept($candidate)) {
                    return $results;
                }
            }

            $period = self::nextPeriod($rule, $period, $rule['interval']);
        }

        return $results;
    }

    /**
     * Fills in the parts RFC 5545 takes from DTSTART when the rule leaves
     * them out ("FREQ=MONTHLY" = on the day of the month of DTSTART …).
     */
    private static function withDefaults(array $rule, DateTimeImmutable $base): array
    {
        $hasDayRule = $rule['byweekno'] || $rule['byyearday'] || $rule['bymonthday'] || $rule['byday'];

        if (!$hasDayRule) {
            switch ($rule['freq']) {
                case 'YEARLY':
                    $rule['bymonth'] = $rule['bymonth'] ?: [(int) $base->format('n')];
                    $rule['bymonthday'] = [(int) $base->format('j')];

                    break;

                case 'MONTHLY':
                    $rule['bymonthday'] = [(int) $base->format('j')];

                    break;

                case 'WEEKLY':
                    $rule['byday'] = [[0, (int) $base->format('N')]];

                    break;
            }
        }

        return $rule;
    }

    /**
     * fn (wall clock, real time): bool – true once an occurrence lies after UNTIL.
     * UNTIL with "Z" is a moment in UTC, a date covers the whole day, anything
     * else is wall-clock time in the zone of DTSTART.
     */
    private static function untilCheck(?string $until, DateTimeZone $zone, bool $dateOnly): Closure
    {
        if ($until === null) {
            return fn () => false;
        }

        if (preg_match('/^(\d{8})(?:T(\d{6})(Z?))?$/', $until, $match) !== 1) {
            return fn () => false;
        }

        if ($dateOnly || empty($match[2])) {
            $lastDay = $match[1];

            return fn (DateTimeImmutable $wallClock) => $wallClock->format('Ymd') > $lastDay;
        }

        if ($match[3] === 'Z') {
            $limit = DateTimeImmutable::createFromFormat('YmdHis', $match[1] . $match[2], new DateTimeZone('UTC'));

            return fn (DateTimeImmutable $wallClock, DateTimeImmutable $real) => $real > $limit;
        }

        $limit = $match[1] . $match[2];

        return fn (DateTimeImmutable $wallClock) => $wallClock->format('YmdHis') > $limit;
    }

    /**
     * Start of the period (year, month, week, day, hour, minute, second) that contains $moment
     */
    private static function periodStart(array $rule, DateTimeImmutable $moment): DateTimeImmutable
    {
        return match ($rule['freq']) {
            'YEARLY' => $moment->setDate((int) $moment->format('Y'), 1, 1)->setTime(0, 0),
            'MONTHLY' => $moment->setDate((int) $moment->format('Y'), (int) $moment->format('n'), 1)->setTime(0, 0),
            'WEEKLY' => $moment->setTime(0, 0)->modify('-' . (((int) $moment->format('N') - $rule['wkst'] + 7) % 7) . ' days'),
            'DAILY' => $moment->setTime(0, 0),
            'HOURLY' => $moment->setTime((int) $moment->format('G'), 0),
            'MINUTELY' => $moment->setTime((int) $moment->format('G'), (int) $moment->format('i')),
            default => $moment,
        };
    }

    private static function nextPeriod(array $rule, DateTimeImmutable $period, int $steps): DateTimeImmutable
    {
        return match ($rule['freq']) {
            'YEARLY' => $period->modify('+' . $steps . ' years'),
            'MONTHLY' => $period->modify('+' . $steps . ' months'),
            'WEEKLY' => $period->modify('+' . (7 * $steps) . ' days'),
            'DAILY' => $period->modify('+' . $steps . ' days'),
            'HOURLY' => $period->modify('+' . $steps . ' hours'),
            'MINUTELY' => $period->modify('+' . $steps . ' minutes'),
            default => $period->modify('+' . $steps . ' seconds'),
        };
    }

    /**
     * Jumps from the first period to the last one before $target that is a
     * multiple of INTERVAL away (only allowed without COUNT).
     */
    private static function skipTo(array $rule, DateTimeImmutable $period, DateTimeImmutable $target): DateTimeImmutable
    {
        if ($target <= $period) {
            return $period;
        }

        $distance = match ($rule['freq']) {
            'YEARLY' => (int) $target->format('Y') - (int) $period->format('Y'),
            'MONTHLY' => ((int) $target->format('Y') - (int) $period->format('Y')) * 12
                + (int) $target->format('n') - (int) $period->format('n'),
            'WEEKLY' => intdiv($target->getTimestamp() - $period->getTimestamp(), 7 * 86400),
            'DAILY' => intdiv($target->getTimestamp() - $period->getTimestamp(), 86400),
            'HOURLY' => intdiv($target->getTimestamp() - $period->getTimestamp(), 3600),
            'MINUTELY' => intdiv($target->getTimestamp() - $period->getTimestamp(), 60),
            default => $target->getTimestamp() - $period->getTimestamp(),
        };

        $steps = (intdiv($distance, $rule['interval']) - 1) * $rule['interval'];

        return $steps > 0 ? self::nextPeriod($rule, $period, $steps) : $period;
    }

    /**
     * The occurrences of one period in wall-clock time, sorted, after BYSETPOS
     *
     * @return DateTimeImmutable[]
     */
    private static function candidates(array $rule, DateTimeImmutable $period, DateTimeImmutable $base, bool $dateOnly): array
    {
        $days = array_values(array_filter(
            self::daysOfPeriod($rule, $period),
            fn (array $day) => self::dayMatches($rule, $day),
        ));

        if ($days === []) {
            return [];
        }

        $times = self::timesOfPeriod($rule, $period, $base, $dateOnly);
        $set = [];

        foreach ($days as $day) {
            foreach ($times as [$hour, $minute, $second]) {
                $set[] = $day['date']->setTime($hour, $minute, min($second, 59));
            }
        }

        sort($set);

        if ($rule['bysetpos'] === []) {
            return $set;
        }

        $selected = [];
        $total = count($set);
        foreach ($rule['bysetpos'] as $position) {
            $index = $position > 0 ? $position - 1 : $total + $position;

            if ($index >= 0 && $index < $total) {
                $selected[$index] = $set[$index];
            }
        }
        ksort($selected);

        return array_values($selected);
    }

    /**
     * The days of a period. For YEARLY with BYWEEKNO the "year" runs from the
     * first day of week 1 to the day before week 1 of the next year, so it can
     * start in December or end in January.
     *
     * @return array<int, array{date: DateTimeImmutable, weekno?: int, weeks?: int}>
     */
    private static function daysOfPeriod(array $rule, DateTimeImmutable $period): array
    {
        $days = [];

        switch ($rule['freq']) {
            case 'YEARLY':
                $year = (int) $period->format('Y');

                if ($rule['byweekno']) {
                    $first = self::firstDayOfWeekOne($year, $rule['wkst'], $period);
                    $next = self::firstDayOfWeekOne($year + 1, $rule['wkst'], $period);
                    $weeks = intdiv($next->getTimestamp() - $first->getTimestamp(), 7 * 86400);

                    for ($day = $first, $i = 0; $day < $next; $day = $day->modify('+1 day'), $i++) {
                        $days[] = ['date' => $day, 'weekno' => intdiv($i, 7) + 1, 'weeks' => $weeks];
                    }

                    return $days;
                }

                $length = (int) $period->format('L') === 1 ? 366 : 365;

                break;

            case 'MONTHLY':
                $length = (int) $period->format('t');

                break;

            case 'WEEKLY':
                $length = 7;

                break;

            default:
                $length = 1;
        }

        $day = $period->setTime(0, 0);
        for ($i = 0; $i < $length; $i++) {
            $days[] = ['date' => $day];
            $day = $day->modify('+1 day');
        }

        return $days;
    }

    private static function firstDayOfWeekOne(int $year, int $wkst, DateTimeImmutable $like): DateTimeImmutable
    {
        $january = $like->setDate($year, 1, 1)->setTime(0, 0);
        $offset = ((int) $january->format('N') - $wkst + 7) % 7;

        // week 1 is the first week with at least four days in the new year
        return $offset <= 3
            ? $january->modify('-' . $offset . ' days')
            : $january->modify('+' . (7 - $offset) . ' days');
    }

    private static function dayMatches(array $rule, array $day): bool
    {
        $date = $day['date'];
        $freq = $rule['freq'];
        $month = (int) $date->format('n');
        $monthDay = (int) $date->format('j');
        $daysInMonth = (int) $date->format('t');
        $yearDay = (int) $date->format('z') + 1;
        $daysInYear = (int) $date->format('L') === 1 ? 366 : 365;
        $weekday = (int) $date->format('N');

        if ($rule['bymonth'] && !in_array($month, $rule['bymonth'], true)) {
            return false;
        }

        if ($rule['byweekno'] && isset($day['weekno'])) {
            $negative = $day['weekno'] - $day['weeks'] - 1;

            if (!in_array($day['weekno'], $rule['byweekno'], true) && !in_array($negative, $rule['byweekno'], true)) {
                return false;
            }
        }

        if ($rule['byyearday'] && !in_array($freq, ['MONTHLY', 'WEEKLY'], true)) {
            if (
                !in_array($yearDay, $rule['byyearday'], true)
                && !in_array($yearDay - $daysInYear - 1, $rule['byyearday'], true)
            ) {
                return false;
            }
        }

        if ($rule['bymonthday'] && $freq !== 'WEEKLY') {
            if (
                !in_array($monthDay, $rule['bymonthday'], true)
                && !in_array($monthDay - $daysInMonth - 1, $rule['bymonthday'], true)
            ) {
                return false;
            }
        }

        if ($rule['byday']) {
            // ordinals count within the month (MONTHLY, or YEARLY with BYMONTH)
            // or within the year (YEARLY); elsewhere they are ignored
            $inMonth = $freq === 'MONTHLY' || ($freq === 'YEARLY' && $rule['bymonth']);
            $inYear = $freq === 'YEARLY' && !$rule['bymonth'] && !$rule['byweekno'];
            $position = $inMonth ? $monthDay : $yearDay;
            $length = $inMonth ? $daysInMonth : $daysInYear;
            $fromStart = intdiv($position - 1, 7) + 1;
            $fromEnd = -(intdiv($length - $position, 7) + 1);
            $matches = false;

            foreach ($rule['byday'] as [$ordinal, $day]) {
                if ($day !== $weekday) {
                    continue;
                }

                if ($ordinal === 0 || (!$inMonth && !$inYear) || $ordinal === $fromStart || $ordinal === $fromEnd) {
                    $matches = true;

                    break;
                }
            }

            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    /**
     * Times of day within a period, as [hour, minute, second]
     *
     * @return array<int, array{0: int, 1: int, 2: int}>
     */
    private static function timesOfPeriod(array $rule, DateTimeImmutable $period, DateTimeImmutable $base, bool $dateOnly): array
    {
        if ($dateOnly) {
            return [[0, 0, 0]];
        }

        $hours = $rule['byhour'] ?: [(int) $base->format('G')];
        $minutes = $rule['byminute'] ?: [(int) $base->format('i')];
        $seconds = $rule['bysecond'] ?: [(int) $base->format('s')];

        switch ($rule['freq']) {
            case 'HOURLY':
                $hours = [(int) $period->format('G')];
                if ($rule['byhour'] && !in_array($hours[0], $rule['byhour'], true)) {
                    return [];
                }

                break;

            case 'MINUTELY':
                $hours = [(int) $period->format('G')];
                $minutes = [(int) $period->format('i')];
                if (
                    ($rule['byhour'] && !in_array($hours[0], $rule['byhour'], true))
                    || ($rule['byminute'] && !in_array($minutes[0], $rule['byminute'], true))
                ) {
                    return [];
                }

                break;

            case 'SECONDLY':
                $hours = [(int) $period->format('G')];
                $minutes = [(int) $period->format('i')];
                $seconds = [(int) $period->format('s')];
                if (
                    ($rule['byhour'] && !in_array($hours[0], $rule['byhour'], true))
                    || ($rule['byminute'] && !in_array($minutes[0], $rule['byminute'], true))
                    || ($rule['bysecond'] && !in_array($seconds[0], $rule['bysecond'], true))
                ) {
                    return [];
                }

                break;
        }

        $times = [];
        foreach ($hours as $hour) {
            foreach ($minutes as $minute) {
                foreach ($seconds as $second) {
                    $times[] = [$hour, $minute, $second];
                }
            }
        }

        return $times;
    }
}

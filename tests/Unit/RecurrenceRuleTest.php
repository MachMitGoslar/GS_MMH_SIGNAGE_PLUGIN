<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The examples of RFC 5545, section 3.8.5.3 (DTSTART in America/New_York),
 * plus edge cases: leap days, short months, week numbers across the turn of
 * the year, daylight saving time, UNTIL variants, skipping ahead with INTERVAL.
 */
class RecurrenceRuleTest extends TestCase
{
    /**
     * @return string[] the occurrences, formatted
     */
    private function dates(
        string $rrule,
        string $start,
        string $zone = 'America/New_York',
        string $format = 'Y-m-d',
        int $limit = 200,
        string $from = '1990-01-01',
        string $to = '2040-01-01',
        bool $dateOnly = false,
    ): array {
        $timezone = new DateTimeZone($zone);
        $occurrences = RecurrenceRule::occurrences(
            $rrule,
            new DateTimeImmutable($start, $timezone),
            new DateTimeImmutable($from, $timezone),
            new DateTimeImmutable($to, $timezone),
            $dateOnly,
        );

        return array_map(fn ($date) => $date->format($format), array_slice($occurrences, 0, $limit));
    }

    /**
     * rule, DTSTART, expected dates (Y-m-d), how many to compare (0 = all)
     */
    public static function rfcExamples(): array
    {
        return [
            'daily, 10 times' => ['FREQ=DAILY;COUNT=10', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-03', '1997-09-04', '1997-09-05', '1997-09-06',
                '1997-09-07', '1997-09-08', '1997-09-09', '1997-09-10', '1997-09-11',
            ], 0],
            'every 10 days, 5 times' => ['FREQ=DAILY;INTERVAL=10;COUNT=5', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-12', '1997-09-22', '1997-10-02', '1997-10-12',
            ], 0],
            'every other day' => ['FREQ=DAILY;INTERVAL=2', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-04', '1997-09-06', '1997-09-08',
            ], 4],
            'weekly, 10 times' => ['FREQ=WEEKLY;COUNT=10', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-09', '1997-09-16', '1997-09-23', '1997-09-30',
                '1997-10-07', '1997-10-14', '1997-10-21', '1997-10-28', '1997-11-04',
            ], 0],
            'every other week' => ['FREQ=WEEKLY;INTERVAL=2;WKST=SU', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-16', '1997-09-30', '1997-10-14', '1997-10-28',
                '1997-11-11', '1997-11-25', '1997-12-09', '1997-12-23', '1998-01-06',
            ], 10],
            'tuesday and thursday for five weeks' => ['FREQ=WEEKLY;UNTIL=19971007T000000Z;WKST=SU;BYDAY=TU,TH', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-04', '1997-09-09', '1997-09-11', '1997-09-16',
                '1997-09-18', '1997-09-23', '1997-09-25', '1997-09-30', '1997-10-02',
            ], 0],
            'every other week mo, we, fr until 24.12.' => [
                'FREQ=WEEKLY;INTERVAL=2;UNTIL=19971224T000000Z;WKST=SU;BYDAY=MO,WE,FR', '1997-09-01 09:00', [
                    '1997-09-01', '1997-09-03', '1997-09-05', '1997-09-15', '1997-09-17', '1997-09-19',
                    '1997-09-29', '1997-10-01', '1997-10-03', '1997-10-13', '1997-10-15', '1997-10-17',
                    '1997-10-27', '1997-10-29', '1997-10-31', '1997-11-10', '1997-11-12', '1997-11-14',
                    '1997-11-24', '1997-11-26', '1997-11-28', '1997-12-08', '1997-12-10', '1997-12-12',
                    '1997-12-22',
                ], 0,
            ],
            'every other week tu, th, 8 times' => ['FREQ=WEEKLY;INTERVAL=2;COUNT=8;WKST=SU;BYDAY=TU,TH', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-04', '1997-09-16', '1997-09-18',
                '1997-09-30', '1997-10-02', '1997-10-14', '1997-10-16',
            ], 0],
            'first friday, 10 times' => ['FREQ=MONTHLY;COUNT=10;BYDAY=1FR', '1997-09-05 09:00', [
                '1997-09-05', '1997-10-03', '1997-11-07', '1997-12-05', '1998-01-02',
                '1998-02-06', '1998-03-06', '1998-04-03', '1998-05-01', '1998-06-05',
            ], 0],
            'first and last sunday every other month' => ['FREQ=MONTHLY;INTERVAL=2;COUNT=10;BYDAY=1SU,-1SU', '1997-09-07 09:00', [
                '1997-09-07', '1997-09-28', '1997-11-02', '1997-11-30', '1998-01-04',
                '1998-01-25', '1998-03-01', '1998-03-29', '1998-05-03', '1998-05-31',
            ], 0],
            'second to last monday' => ['FREQ=MONTHLY;COUNT=6;BYDAY=-2MO', '1997-09-22 09:00', [
                '1997-09-22', '1997-10-20', '1997-11-17', '1997-12-22', '1998-01-19', '1998-02-16',
            ], 0],
            'third to last day' => ['FREQ=MONTHLY;BYMONTHDAY=-3', '1997-09-28 09:00', [
                '1997-09-28', '1997-10-29', '1997-11-28', '1997-12-29', '1998-01-29', '1998-02-26',
            ], 6],
            '2nd and 15th' => ['FREQ=MONTHLY;COUNT=10;BYMONTHDAY=2,15', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-15', '1997-10-02', '1997-10-15', '1997-11-02',
                '1997-11-15', '1997-12-02', '1997-12-15', '1998-01-02', '1998-01-15',
            ], 0],
            'first and last day' => ['FREQ=MONTHLY;COUNT=10;BYMONTHDAY=1,-1', '1997-09-30 09:00', [
                '1997-09-30', '1997-10-01', '1997-10-31', '1997-11-01', '1997-11-30',
                '1997-12-01', '1997-12-31', '1998-01-01', '1998-01-31', '1998-02-01',
            ], 0],
            'every 18 months, 10th to 15th' => ['FREQ=MONTHLY;INTERVAL=18;COUNT=10;BYMONTHDAY=10,11,12,13,14,15', '1997-09-10 09:00', [
                '1997-09-10', '1997-09-11', '1997-09-12', '1997-09-13', '1997-09-14',
                '1997-09-15', '1999-03-10', '1999-03-11', '1999-03-12', '1999-03-13',
            ], 0],
            'every tuesday, every other month' => ['FREQ=MONTHLY;INTERVAL=2;BYDAY=TU', '1997-09-02 09:00', [
                '1997-09-02', '1997-09-09', '1997-09-16', '1997-09-23', '1997-09-30',
                '1997-11-04', '1997-11-11', '1997-11-18', '1997-11-25', '1998-01-06',
            ], 10],
            'june and july' => ['FREQ=YEARLY;COUNT=10;BYMONTH=6,7', '1997-06-10 09:00', [
                '1997-06-10', '1997-07-10', '1998-06-10', '1998-07-10', '1999-06-10',
                '1999-07-10', '2000-06-10', '2000-07-10', '2001-06-10', '2001-07-10',
            ], 0],
            'every other year, january to march' => ['FREQ=YEARLY;INTERVAL=2;COUNT=10;BYMONTH=1,2,3', '1997-03-10 09:00', [
                '1997-03-10', '1999-01-10', '1999-02-10', '1999-03-10', '2001-01-10',
                '2001-02-10', '2001-03-10', '2003-01-10', '2003-02-10', '2003-03-10',
            ], 0],
            'every third year, days 1, 100, 200' => ['FREQ=YEARLY;INTERVAL=3;COUNT=10;BYYEARDAY=1,100,200', '1997-01-01 09:00', [
                '1997-01-01', '1997-04-10', '1997-07-19', '2000-01-01', '2000-04-09',
                '2000-07-18', '2003-01-01', '2003-04-10', '2003-07-19', '2006-01-01',
            ], 0],
            '20th monday of the year' => ['FREQ=YEARLY;BYDAY=20MO', '1997-05-19 09:00', [
                '1997-05-19', '1998-05-18', '1999-05-17',
            ], 3],
            'monday of week 20' => ['FREQ=YEARLY;BYWEEKNO=20;BYDAY=MO', '1997-05-12 09:00', [
                '1997-05-12', '1998-05-11', '1999-05-17',
            ], 3],
            'every thursday in march' => ['FREQ=YEARLY;BYMONTH=3;BYDAY=TH', '1997-03-13 09:00', [
                '1997-03-13', '1997-03-20', '1997-03-27', '1998-03-05', '1998-03-12',
                '1998-03-19', '1998-03-26', '1999-03-04', '1999-03-11', '1999-03-18', '1999-03-25',
            ], 11],
            'every thursday in summer' => ['FREQ=YEARLY;BYDAY=TH;BYMONTH=6,7,8', '1997-06-05 09:00', [
                '1997-06-05', '1997-06-12', '1997-06-19', '1997-06-26', '1997-07-03', '1997-07-10',
                '1997-07-17', '1997-07-24', '1997-07-31', '1997-08-07', '1997-08-14', '1997-08-21',
                '1997-08-28', '1998-06-04',
            ], 14],
            'first saturday after the first sunday' => ['FREQ=MONTHLY;BYDAY=SA;BYMONTHDAY=7,8,9,10,11,12,13', '1997-09-13 09:00', [
                '1997-09-13', '1997-10-11', '1997-11-08', '1997-12-13', '1998-01-10',
                '1998-02-07', '1998-03-07', '1998-04-11', '1998-05-09', '1998-06-13',
            ], 10],
            'us presidential election day' => ['FREQ=YEARLY;INTERVAL=4;BYMONTH=11;BYDAY=TU;BYMONTHDAY=2,3,4,5,6,7,8', '1996-11-05 09:00', [
                '1996-11-05', '2000-11-07', '2004-11-02',
            ], 3],
            'third of tu, we, th' => ['FREQ=MONTHLY;COUNT=3;BYDAY=TU,WE,TH;BYSETPOS=3', '1997-09-04 09:00', [
                '1997-09-04', '1997-10-07', '1997-11-06',
            ], 0],
            'second to last weekday' => ['FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-2', '1997-09-29 09:00', [
                '1997-09-29', '1997-10-30', '1997-11-27', '1997-12-30', '1998-01-29', '1998-02-26', '1998-03-30',
            ], 7],
            'wkst monday' => ['FREQ=WEEKLY;INTERVAL=2;COUNT=4;BYDAY=TU,SU;WKST=MO', '1997-08-05 09:00', [
                '1997-08-05', '1997-08-10', '1997-08-19', '1997-08-24',
            ], 0],
            'wkst sunday' => ['FREQ=WEEKLY;INTERVAL=2;COUNT=4;BYDAY=TU,SU;WKST=SU', '1997-08-05 09:00', [
                '1997-08-05', '1997-08-17', '1997-08-19', '1997-08-31',
            ], 0],
            'no 30th of february' => ['FREQ=MONTHLY;BYMONTHDAY=15,30;COUNT=5', '2007-01-15 09:00', [
                '2007-01-15', '2007-01-30', '2007-02-15', '2007-03-15', '2007-03-30',
            ], 0],
        ];
    }

    #[DataProvider('rfcExamples')]
    public function testRfcExample(string $rrule, string $start, array $expected, int $compare): void
    {
        $dates = $this->dates($rrule, $start, limit: $compare ?: 200);

        $this->assertSame($expected, $dates);
    }

    public function testEveryDayOfJanuaryForThreeYears(): void
    {
        $yearly = $this->dates('FREQ=YEARLY;UNTIL=20000131T140000Z;BYMONTH=1;BYDAY=SU,MO,TU,WE,TH,FR,SA', '1998-01-01 09:00');
        $daily = $this->dates('FREQ=DAILY;UNTIL=20000131T140000Z;BYMONTH=1', '1998-01-01 09:00');

        $this->assertCount(93, $yearly);
        $this->assertSame($yearly, $daily);
        $this->assertSame('2000-01-31', end($yearly));
    }

    public function testDailyUntilIsInclusiveAndUtc(): void
    {
        $dates = $this->dates('FREQ=DAILY;UNTIL=19971224T000000Z', '1997-09-02 09:00');

        $this->assertCount(113, $dates);
        $this->assertSame('1997-12-23', end($dates));
    }

    public function testFridayTheThirteenth(): void
    {
        // RFC: DTSTART is excluded with EXDATE there; here it simply is the first occurrence
        $dates = $this->dates('FREQ=MONTHLY;BYDAY=FR;BYMONTHDAY=13', '1997-09-02 09:00', limit: 6);

        $this->assertSame(['1997-09-02', '1998-02-13', '1998-03-13', '1998-11-13', '1999-08-13', '2000-10-13'], $dates);
    }

    public function testHourlyMinutelyAndTimeLists(): void
    {
        $this->assertSame(
            ['09:00', '12:00', '15:00'],
            $this->dates('FREQ=HOURLY;INTERVAL=3;UNTIL=19970902T170000', '1997-09-02 09:00', format: 'H:i'),
        );
        $this->assertSame(
            ['09:00', '09:15', '09:30', '09:45', '10:00', '10:15'],
            $this->dates('FREQ=MINUTELY;INTERVAL=15;COUNT=6', '1997-09-02 09:00', format: 'H:i'),
        );
        $this->assertSame(
            ['09:00', '10:30', '12:00', '13:30'],
            $this->dates('FREQ=MINUTELY;INTERVAL=90;COUNT=4', '1997-09-02 09:00', format: 'H:i'),
        );

        $daily = $this->dates('FREQ=DAILY;BYHOUR=9,10,11,12,13,14,15,16;BYMINUTE=0,20,40', '1997-09-02 09:00', format: 'Y-m-d H:i', limit: 25);
        $minutely = $this->dates('FREQ=MINUTELY;INTERVAL=20;BYHOUR=9,10,11,12,13,14,15,16', '1997-09-02 09:00', format: 'Y-m-d H:i', limit: 25);

        $this->assertSame('1997-09-02 16:40', $daily[23]);
        $this->assertSame('1997-09-03 09:00', $daily[24]);
        $this->assertSame($daily, $minutely);
    }

    public function testLeapDayOnlyInLeapYears(): void
    {
        $this->assertSame(
            ['2024-02-29', '2028-02-29', '2032-02-29'],
            $this->dates('FREQ=YEARLY;COUNT=3', '2024-02-29 10:00', 'Europe/Berlin'),
        );
    }

    public function testThirtyFirstSkipsShortMonths(): void
    {
        $this->assertSame(
            ['2026-01-31', '2026-03-31', '2026-05-31', '2026-07-31'],
            $this->dates('FREQ=MONTHLY;COUNT=4', '2026-01-31 10:00', 'Europe/Berlin'),
        );
        // the last day of every month instead
        $this->assertSame(
            ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30'],
            $this->dates('FREQ=MONTHLY;COUNT=4;BYMONTHDAY=-1', '2026-01-31 10:00', 'Europe/Berlin'),
        );
    }

    public function testWeekNumbersAcrossTheTurnOfTheYear(): void
    {
        // week 1 of 2025 starts on 30.12.2024, week 1 of 2026 on 29.12.2025
        $this->assertSame(
            ['2024-01-01', '2024-12-30', '2025-12-29', '2027-01-04'],
            $this->dates('FREQ=YEARLY;BYWEEKNO=1;BYDAY=MO;COUNT=4', '2024-01-01 10:00', 'Europe/Berlin'),
        );
        // only years with 53 weeks have a week 53
        $this->assertSame(
            ['2020-12-28', '2026-12-28'],
            $this->dates('FREQ=YEARLY;BYWEEKNO=53;BYDAY=MO;COUNT=2', '2020-12-28 10:00', 'Europe/Berlin'),
        );
        // -1 = the last week of the year
        $this->assertSame(
            ['2025-12-22', '2026-12-28'],
            $this->dates('FREQ=YEARLY;BYWEEKNO=-1;BYDAY=MO;COUNT=2', '2025-12-22 10:00', 'Europe/Berlin'),
        );
    }

    public function testLastDayOfTheYear(): void
    {
        $this->assertSame(
            ['2023-12-31', '2024-12-31', '2025-12-31'],
            $this->dates('FREQ=YEARLY;BYYEARDAY=-1;COUNT=3', '2023-12-31 10:00', 'Europe/Berlin'),
        );
    }

    public function testLastWorkdayOfTheMonth(): void
    {
        $this->assertSame(
            ['2026-11-30', '2026-12-31', '2027-01-29', '2027-02-26'],
            $this->dates('FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1;COUNT=4', '2026-11-30 10:00', 'Europe/Berlin'),
        );
    }

    public function testWallClockTimeStaysAcrossDaylightSavingTime(): void
    {
        // Berlin switches to winter time on 25.10.2026
        $occurrences = RecurrenceRule::occurrences(
            'FREQ=WEEKLY;BYDAY=TH;COUNT=3',
            new DateTimeImmutable('2026-10-15 18:00', new DateTimeZone('Europe/Berlin')),
            new DateTimeImmutable('2026-01-01'),
            new DateTimeImmutable('2027-01-01'),
        );

        $this->assertSame(['18:00', '18:00', '18:00'], array_map(fn ($d) => $d->format('H:i'), $occurrences));
        $this->assertSame(['16:00', '16:00', '17:00'], array_map(fn ($d) => $d->setTimezone(new DateTimeZone('UTC'))->format('H:i'), $occurrences));
    }

    public function testUtcStartKeepsUtcTime(): void
    {
        // DTSTART with "Z": the rule runs in UTC, the local time moves with DST
        $occurrences = RecurrenceRule::occurrences(
            'FREQ=WEEKLY;COUNT=3',
            new DateTimeImmutable('2026-10-15 16:00', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-01-01'),
            new DateTimeImmutable('2027-01-01'),
        );

        $this->assertSame(
            ['18:00', '18:00', '17:00'],
            array_map(fn ($d) => $d->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i'), $occurrences),
        );
    }

    public function testTimeInTheSpringGapMovesToTheNextValidTime(): void
    {
        // 29.3.2026, 02:30 does not exist in Berlin
        $this->assertSame(
            ['2026-03-28 02:30', '2026-03-29 03:30', '2026-03-30 02:30'],
            $this->dates('FREQ=DAILY;COUNT=3', '2026-03-28 02:30', 'Europe/Berlin', 'Y-m-d H:i'),
        );
    }

    public function testAllDayEventsStayOnTheirDate(): void
    {
        $this->assertSame(
            ['2026-10-22 00:00', '2026-10-29 00:00', '2026-11-05 00:00'],
            $this->dates('FREQ=WEEKLY;COUNT=3', '2026-10-22', 'Europe/Berlin', 'Y-m-d H:i', dateOnly: true),
        );
    }

    public function testUntilVariants(): void
    {
        // a date: the whole last day counts
        $this->assertSame(
            ['2026-11-16', '2026-11-23', '2026-11-30'],
            $this->dates('FREQ=WEEKLY;UNTIL=20261130', '2026-11-16 18:00', 'Europe/Berlin'),
        );
        // without "Z": wall-clock time, 18:00 is after 17:59
        $this->assertSame(
            ['2026-11-16', '2026-11-23'],
            $this->dates('FREQ=WEEKLY;UNTIL=20261130T175900', '2026-11-16 18:00', 'Europe/Berlin'),
        );
        // Oveda: UNTIL at midnight of the last day
        $oveda = $this->dates('FREQ=MONTHLY;UNTIL=20271109T000000;BYDAY=+2MO', '2026-11-09 18:00', 'Europe/Berlin');
        $this->assertSame('2027-11-08', end($oveda));
    }

    public function testCountIsCountedFromTheStartEvenOutsideTheRange(): void
    {
        $this->assertSame([], $this->dates('FREQ=DAILY;COUNT=3', '2026-01-01 10:00', 'Europe/Berlin', from: '2026-06-01'));
        $this->assertSame(
            ['2026-01-03'],
            $this->dates('FREQ=DAILY;COUNT=3', '2026-01-01 10:00', 'Europe/Berlin', from: '2026-01-03'),
        );
    }

    public function testSkippingAheadKeepsTheInterval(): void
    {
        // every other Thursday since May 2023, asked for December 2026
        $this->assertSame(
            ['2026-12-03', '2026-12-17', '2026-12-31'],
            $this->dates('FREQ=WEEKLY;INTERVAL=2;BYDAY=TH', '2023-05-25 15:00', 'Europe/Berlin', from: '2026-11-20', to: '2027-01-01'),
        );
        // HOURLY counts wall-clock hours: 7752 hours from 1.1. to 20.11., next multiple of 7 is 04:00
        $this->assertSame(
            ['2026-11-20 04:00', '2026-11-20 11:00', '2026-11-20 18:00'],
            $this->dates('FREQ=HOURLY;INTERVAL=7', '2026-01-01 00:00', 'Europe/Berlin', 'Y-m-d H:i', from: '2026-11-20', to: '2026-11-21'),
        );
    }

    public function testStartThatDoesNotMatchTheRuleCountsOnce(): void
    {
        $this->assertSame(
            ['2026-11-09', '2026-11-23', '2026-12-28'],
            $this->dates('FREQ=MONTHLY;BYDAY=4MO;COUNT=3', '2026-11-09 18:00', 'Europe/Berlin'),
        );
    }

    public function testInvalidRules(): void
    {
        $this->assertNull(RecurrenceRule::parse('INTERVAL=2'));
        $this->assertNull(RecurrenceRule::parse('FREQ=FORTNIGHTLY'));
        $this->assertNull(RecurrenceRule::parse('FREQ=MONTHLY;BYDAY=XX'));
        $this->assertNull(RecurrenceRule::parse('FREQ=MONTHLY;BYMONTHDAY=0'));
        $this->assertSame([], $this->dates('FREQ=NEVER', '2026-01-01 10:00', 'Europe/Berlin'));

        // single invalid values are left out, lower case is fine
        $this->assertSame([[2, 1]], RecurrenceRule::parse('freq=monthly;byday=+2mo,9ZZ')['byday']);
    }

    public function testRuleThatNeverMatchesEnds(): void
    {
        $started = microtime(true);

        $this->assertSame(
            ['2026-01-30'],
            $this->dates('FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30', '2026-01-30 10:00', 'Europe/Berlin'),
        );
        $this->assertLessThan(5, microtime(true) - $started);
    }
}

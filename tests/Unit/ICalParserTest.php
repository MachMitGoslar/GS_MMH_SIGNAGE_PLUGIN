<?php

use PHPUnit\Framework\TestCase;

class ICalParserTest extends TestCase
{
    public function testAllDayEventHasNoClockTime(): void
    {
        $event = ICalParser::formatEventForDisplay([
            'title' => 'Fest',
            'location' => 'Hof',
            'description' => '',
            'start' => '2026-10-31',
            'end' => '',
            'all_day' => true,
        ]);

        $this->assertSame('2026-10-31', $event['date']);
        $this->assertSame('Ganztägig', $event['time']);
        $this->assertArrayNotHasKey('end_time', $event);
    }

    public function testTimedEventFormatsStartAndEnd(): void
    {
        $event = ICalParser::formatEventForDisplay([
            'title' => 'Treffen',
            'location' => '',
            'description' => '',
            'start' => '2026-10-31 14:30:00',
            'end' => '2026-10-31 16:00:00',
            'all_day' => false,
        ]);

        $this->assertSame('2026-10-31', $event['date']);
        $this->assertSame('14:30', $event['time']);
        $this->assertSame('16:00', $event['end_time']);
    }

    /**
     * Occurrences as the calendar slide gets them, between 1.11.2026 and
     * 30.4.2027, formatted "d.m. H:i" (Berlin).
     *
     * @param string[] $events VEVENT bodies, one array of lines each
     */
    private function calendar(array $events, string $format = 'd.m. H:i', string $to = '2027-04-30 23:59'): array
    {
        $lines = ['BEGIN:VCALENDAR'];
        foreach ($events as $event) {
            array_push($lines, 'BEGIN:VEVENT', ...$event);
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        $timezone = new DateTimeZone('Europe/Berlin');
        $occurrences = ICalParser::expandEventsForRange(
            ICalParser::parseIcal(implode("\r\n", $lines)),
            (new DateTimeImmutable('2026-11-01', $timezone))->getTimestamp(),
            (new DateTimeImmutable($to, $timezone))->getTimestamp(),
        );
        usort($occurrences, fn ($a, $b) => $a['start_timestamp'] <=> $b['start_timestamp']);

        return array_map(
            fn (array $event) => (new DateTimeImmutable('@' . $event['start_timestamp']))
                ->setTimezone($timezone)
                ->format($format),
            $occurrences,
        );
    }

    /**
     * Dates (d.m.) of a recurring 14:30–16:00 event
     */
    private function occurrences(string $rrule, string $start = '20261109T143000', array $extra = []): array
    {
        return $this->calendar([[
            'UID:treffen',
            'SUMMARY:Treffen',
            'DTSTART;TZID=Europe/Berlin:' . $start,
            'DTEND;TZID=Europe/Berlin:' . substr($start, 0, 9) . '160000',
            'RRULE:' . $rrule,
            ...$extra,
        ]], 'd.m.');
    }

    public function testMonthlyNthWeekday(): void
    {
        $fourthMonday = ['23.11.', '28.12.', '25.01.', '22.02.', '22.03.', '26.04.'];

        // Oveda writes "+4MO", RFC 5545 allows the sign (issue #35)
        $this->assertSame($fourthMonday, $this->occurrences('FREQ=MONTHLY;BYDAY=+4MO', '20261123T143000'));
        $this->assertSame($fourthMonday, $this->occurrences('FREQ=MONTHLY;BYDAY=4MO', '20261123T143000'));
    }

    public function testMonthlyLastWeekday(): void
    {
        $this->assertSame(
            ['27.11.', '25.12.', '29.01.', '26.02.', '26.03.', '30.04.'],
            $this->occurrences('FREQ=MONTHLY;BYDAY=-1FR', '20261127T143000'),
        );
    }

    public function testMonthlySeveralWeekdays(): void
    {
        $this->assertSame(
            ['17.11.', '01.12.', '15.12.', '05.01.'],
            array_slice($this->occurrences('FREQ=MONTHLY;BYDAY=1TU,3TU', '20261117T143000'), 0, 4),
        );
    }

    public function testMonthlyEveryWeekdayWithCount(): void
    {
        $this->assertSame(
            ['09.11.', '16.11.', '23.11.', '30.11.', '07.12.'],
            $this->occurrences('FREQ=MONTHLY;BYDAY=MO;COUNT=5'),
        );
    }

    public function testMonthlyWeekdayWithInterval(): void
    {
        $this->assertSame(['09.11.', '11.01.', '08.03.'], $this->occurrences('FREQ=MONTHLY;INTERVAL=2;BYDAY=2MO'));
    }

    public function testMonthlyWeekdayAndMonthDayMustBothMatch(): void
    {
        // Friday the 13th: in this range only in November 2026
        $this->assertSame(['13.11.'], $this->occurrences('FREQ=MONTHLY;BYDAY=FR;BYMONTHDAY=13', '20261113T143000'));
    }

    public function testMonthlyWithoutByDayKeepsTheDayOfMonth(): void
    {
        $this->assertSame(
            ['09.11.', '09.12.', '09.01.', '09.02.', '09.03.', '09.04.'],
            $this->occurrences('FREQ=MONTHLY'),
        );
        $this->assertSame(
            ['15.11.', '15.12.', '15.01.', '15.02.', '15.03.', '15.04.'],
            $this->occurrences('FREQ=MONTHLY;BYMONTHDAY=15', '20261115T143000'),
        );
    }

    public function testWeeklyIsUnchanged(): void
    {
        $this->assertSame(
            ['09.11.', '11.11.', '16.11.', '18.11.'],
            $this->occurrences('FREQ=WEEKLY;BYDAY=MO,WE;COUNT=4'),
        );
    }

    public function testExceptionsInSeveralFormats(): void
    {
        $dates = $this->occurrences('FREQ=WEEKLY;COUNT=8', '20261109T143000', [
            // exact time
            'EXDATE;TZID=Europe/Berlin:20261116T143000',
            // Oveda: midnight of the day, as a list
            'EXDATE:20261123T000000,20261130T000000',
            // a date
            'EXDATE;VALUE=DATE:20261207',
            // UTC
            'EXDATE:20261214T133000Z',
            // another time on that day: not an exception
            'EXDATE;TZID=Europe/Berlin:20261221T100000',
        ]);

        $this->assertSame(['09.11.', '21.12.', '28.12.'], $dates);
    }

    public function testExceptionFoldedOverTwoLines(): void
    {
        $dates = $this->occurrences('FREQ=WEEKLY;COUNT=4', '20261109T143000', [
            'EXDATE:20261116T000000,20261123T000000,202',
            ' 61130T000000',
        ]);

        $this->assertSame(['09.11.'], $dates);
    }

    public function testExtraDates(): void
    {
        $dates = $this->occurrences('FREQ=MONTHLY;COUNT=2', '20261109T143000', [
            'RDATE;TZID=Europe/Berlin:20261111T143000,20261109T143000',
            'RDATE;VALUE=PERIOD:20261120T133000Z/PT1H',
        ]);

        $this->assertSame(['09.11.', '11.11.', '20.11.', '09.12.'], $dates);
    }

    public function testMovedAndCancelledSingleOccurrences(): void
    {
        $dates = $this->calendar([
            ['UID:treff', 'SUMMARY:Treff', 'DTSTART;TZID=Europe/Berlin:20261109T180000', 'RRULE:FREQ=WEEKLY;COUNT=4'],
            // 16.11. moved to Tuesday 19:00
            ['UID:treff', 'SUMMARY:Treff (verschoben)', 'RECURRENCE-ID;TZID=Europe/Berlin:20261116T180000',
                'DTSTART;TZID=Europe/Berlin:20261117T190000'],
            // 23.11. cancelled
            ['UID:treff', 'SUMMARY:Treff', 'RECURRENCE-ID;TZID=Europe/Berlin:20261123T180000',
                'DTSTART;TZID=Europe/Berlin:20261123T180000', 'STATUS:CANCELLED'],
            // another series with the same time is not affected
            ['UID:anderes', 'SUMMARY:Anderes', 'DTSTART;TZID=Europe/Berlin:20261116T180000'],
        ]);

        $this->assertSame(['09.11. 18:00', '16.11. 18:00', '17.11. 19:00', '30.11. 18:00'], $dates);
    }

    public function testCancelledEventsAreLeftOut(): void
    {
        $this->assertSame([], $this->calendar([
            ['UID:a', 'SUMMARY:Fällt aus', 'DTSTART;TZID=Europe/Berlin:20261110T180000', 'STATUS:CANCELLED'],
            ['UID:b', 'SUMMARY:Reihe fällt aus', 'DTSTART;TZID=Europe/Berlin:20261110T180000', 'RRULE:FREQ=DAILY', 'STATUS:CANCELLED'],
        ]));
    }

    public function testDurationInsteadOfEnd(): void
    {
        $events = ICalParser::parseIcal(implode("\r\n", [
            'BEGIN:VEVENT',
            'DTSTART;TZID=Europe/Berlin:20261109T143000',
            'DURATION:PT1H30M',
            'END:VEVENT',
        ]));

        $this->assertSame('2026-11-09 16:00', $events[0]['end']);
    }

    public function testRecurringAllDayEventKeepsItsLengthAcrossDst(): void
    {
        $events = $this->calendar([[
            'UID:fest',
            'DTSTART;VALUE=DATE:20261022',
            'DTEND;VALUE=DATE:20261023',
            'RRULE:FREQ=WEEKLY;COUNT=2',
        ]], 'd.m.', '2026-12-31');
        $this->assertSame([], $events, 'both before the range');

        $occurrences = ICalParser::expandEventsForRange(
            ICalParser::parseIcal(implode("\r\n", [
                'BEGIN:VEVENT', 'UID:fest', 'DTSTART;VALUE=DATE:20261022', 'DTEND;VALUE=DATE:20261023',
                'RRULE:FREQ=WEEKLY;COUNT=2', 'END:VEVENT',
            ])),
            (new DateTimeImmutable('2026-10-01'))->getTimestamp(),
            (new DateTimeImmutable('2026-11-30'))->getTimestamp(),
        );

        $this->assertSame(['2026-10-22', '2026-10-29'], array_column($occurrences, 'start'));
        $this->assertSame(['2026-10-23', '2026-10-30'], array_column($occurrences, 'end'));
    }

    public function testInvalidRuleShowsTheFirstDateOnly(): void
    {
        $this->assertSame(['09.11.'], $this->occurrences('FREQ=SOMETIMES'));
    }

    public function testDescriptionWithoutUrl(): void
    {
        $events = ICalParser::parseIcal(implode("\r\n", [
            'BEGIN:VEVENT',
            'DTSTART;TZID=Europe/Berlin:20261109T143000',
            'DESCRIPTION:Einfach vorbeikommen',
            'END:VEVENT',
        ]));

        $this->assertSame('Einfach vorbeikommen', $events[0]['description']);
    }

    /**
     * The patterns of the real Oveda feed (organizer 539, December 2026)
     */
    public function testOvedaFeed(): void
    {
        $dates = $this->calendar([
            ['UID:sprachcafe', 'SUMMARY:Sprachcafé', 'DTSTART;TZID=Europe/Berlin:20230525T150000',
                'DTEND;TZID=Europe/Berlin:20230525T170000', 'RRULE:FREQ=WEEKLY;BYDAY=TH',
                'EXDATE:20250529T000000,20261126T000000,20261203T000000,202', ' 61210T000000'],
            ['UID:spiele', 'SUMMARY:Spieleabend', 'DTSTART;TZID=Europe/Berlin:20240402T180000',
                'RRULE:FREQ=MONTHLY;BYDAY=+1TU'],
            ['UID:schach2', 'SUMMARY:Schach', 'DTSTART;TZID=Europe/Berlin:20261109T180000',
                'DTEND;TZID=Europe/Berlin:20261109T200000', 'RRULE:FREQ=MONTHLY;UNTIL=20271109T000000;BYDAY=+2MO'],
            ['UID:schach4', 'SUMMARY:Schach', 'DTSTART;TZID=Europe/Berlin:20261123T180000',
                'DTEND;TZID=Europe/Berlin:20261123T200000', 'RRULE:FREQ=MONTHLY;UNTIL=20270228T000000;BYDAY=+4MO'],
        ], 'd.m. H:i', '2026-12-31 23:59');

        $this->assertSame([
            '03.11. 18:00', '05.11. 15:00', '09.11. 18:00', '12.11. 15:00', '19.11. 15:00',
            '23.11. 18:00', '01.12. 18:00', '14.12. 18:00', '17.12. 15:00', '24.12. 15:00',
            '28.12. 18:00', '31.12. 15:00',
        ], $dates);
    }
}

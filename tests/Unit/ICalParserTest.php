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
     * Dates (d.m.) of a recurring event from Mon 9.11.2026, 14:30, between
     * 1.11.2026 and 30.4.2027, as the calendar slide gets them.
     */
    private function occurrences(string $rrule, string $start = '20261109T143000'): array
    {
        $ical = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'BEGIN:VEVENT',
            'SUMMARY:Treffen',
            'DTSTART;TZID=Europe/Berlin:' . $start,
            'DTEND;TZID=Europe/Berlin:' . substr($start, 0, 9) . '160000',
            'RRULE:' . $rrule,
            'END:VEVENT',
            'END:VCALENDAR',
        ]);
        $timezone = new DateTimeZone('Europe/Berlin');
        $events = ICalParser::expandEventsForRange(
            ICalParser::parseIcal($ical),
            (new DateTimeImmutable('2026-11-01', $timezone))->getTimestamp(),
            (new DateTimeImmutable('2027-04-30 23:59', $timezone))->getTimestamp(),
        );

        return array_map(
            fn (array $event) => (new DateTimeImmutable('@' . $event['start_timestamp']))
                ->setTimezone($timezone)
                ->format('d.m.'),
            $events,
        );
    }

    public function testMonthlyNthWeekday(): void
    {
        $fourthMonday = ['23.11.', '28.12.', '25.01.', '22.02.', '22.03.', '26.04.'];

        // Oveda writes "+4MO", RFC 5545 allows the sign (issue #35)
        $this->assertSame($fourthMonday, $this->occurrences('FREQ=MONTHLY;BYDAY=+4MO'));
        $this->assertSame($fourthMonday, $this->occurrences('FREQ=MONTHLY;BYDAY=4MO'));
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
        // the first Tuesday of November (3.11.) lies before the start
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
            $this->occurrences('FREQ=MONTHLY;BYMONTHDAY=15'),
        );
    }

    public function testWeeklyIsUnchanged(): void
    {
        $this->assertSame(
            ['09.11.', '11.11.', '16.11.', '18.11.'],
            $this->occurrences('FREQ=WEEKLY;BYDAY=MO,WE;COUNT=4'),
        );
    }
}

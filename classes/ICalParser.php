<?php

/**
 * ICalParser
 *
 * Parses iCal/ICS feeds for calendar slide display.
 * Supports standard iCal format from Google Calendar, Outlook, etc.
 *
 * @package GS\MMH\Signage
 */
class ICalParser
{
    /**
     * Resolve the timezone used for local calendar comparisons and display.
     */
    private static function getLocalTimezone(): DateTimeZone
    {
        return new DateTimeZone('Europe/Berlin');
    }

    /**
     * The feed text through the cache (see ICalCache).
     *
     * @return array{data: string, fetched: int}|null
     */
    public static function cachedData(string $url): ?array
    {
        return ICalCache::get($url, fn (string $url) => self::fetchIcalData($url));
    }

    /**
     * Revision part of an external calendar feed (see ICalCache::revision).
     */
    public static function revision(string $url): string
    {
        return ICalCache::revision($url, fn (string $url) => self::fetchIcalData($url));
    }

    /**
     * Fetch and parse events from an iCal URL
     *
     * @param string $url iCal feed URL
     * @param string $range Date range filter (today, week, month)
     * @param int $maxEvents Maximum events to return
     * @return array Parsed events
     */
    public static function fetchEvents(string $url, string $range = 'week', int $maxEvents = 5): array
    {
        try {
            // Fetch iCal data
            $cached = self::cachedData($url);
            $icalData = $cached['data'] ?? null;

            if (!$icalData) {
                return [
                    'error' => true,
                    'message' => 'Failed to fetch calendar data',
                    'events' => [],
                ];
            }

            // Parse events
            $events = self::parseIcal($icalData);

            // Filter by date range
            $events = self::filterByRange($events, $range);

            // Sort by start date
            usort($events, function ($a, $b) {
                return $a['start_timestamp'] <=> $b['start_timestamp'];
            });

            // Limit to max events
            $events = array_slice($events, 0, $maxEvents);

            return [
                'error' => false,
                'events' => $events,
                'fetched_at' => date('Y-m-d H:i:s', $cached['fetched']),
            ];
        } catch (Exception $e) {
            error_log('ICalParser Error: ' . $e->getMessage());

            return [
                'error' => true,
                'message' => $e->getMessage(),
                'events' => [],
            ];
        }
    }

    /**
     * Fetch iCal data from URL
     */
    private static function fetchIcalData(string $url): ?string
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'user_agent' => 'GS-MMH-Signage/1.0',
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $data = @file_get_contents($url, false, $context);

        if ($data === false) {
            // Try with cURL as fallback
            if (function_exists('curl_init')) {
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => $url,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_USERAGENT => 'GS-MMH-Signage/1.0',
                ]);
                $data = curl_exec($ch);
                curl_close($ch);
            }
        }

        return $data ?: null;
    }

    /**
     * Parse iCal data into events array
     */
    public static function parseIcal(string $icalData): array
    {
        $events = [];

        // Normalize line endings
        $icalData = str_replace(["\r\n", "\r"], "\n", $icalData);

        // Unfold long lines (iCal spec allows line folding with space/tab)
        $icalData = preg_replace("/\n[ \t]/", '', $icalData);

        // Split into lines
        $lines = explode("\n", $icalData);

        $inEvent = false;
        $currentEvent = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === 'BEGIN:VEVENT') {
                $inEvent = true;
                $currentEvent = [];

                continue;
            }

            if ($line === 'END:VEVENT') {
                $inEvent = false;
                if (!empty($currentEvent)) {
                    $events[] = self::processEvent($currentEvent);
                }

                continue;
            }

            if ($inEvent && strpos($line, ':') !== false) {
                // Parse property
                $colonPos = strpos($line, ':');
                $property = substr($line, 0, $colonPos);
                $value = substr($line, $colonPos + 1);

                // Handle properties with parameters (e.g., DTSTART;TZID=Europe/Berlin:20240115T100000)
                $propertyName = $property;
                $propertyParams = [];

                if (strpos($property, ';') !== false) {
                    $parts = explode(';', $property);
                    $propertyName = $parts[0];
                    for ($i = 1; $i < count($parts); $i++) {
                        if (strpos($parts[$i], '=') !== false) {
                            [$paramName, $paramValue] = explode('=', $parts[$i], 2);
                            $propertyParams[$paramName] = $paramValue;
                        }
                    }
                }
                $currentEvent[$propertyName] = [
                    'value' => $value,
                    'params' => $propertyParams,
                ];

                // EXDATE and RDATE may appear several times
                $currentEvent[$propertyName . '#all'][] = $currentEvent[$propertyName];
            }
        }

        return $events;
    }

    /**
     * Process a single event into standardized format
     */
    private static function processEvent(array $eventData): array
    {
        $event = [
            'title' => '',
            'description' => '',
            'location' => '',
            'start' => null,
            'end' => null,
            'start_timestamp' => 0,
            'end_timestamp' => 0,
            'all_day' => false,
            'uid' => '',
            'rrule' => null,
            'timezone' => self::getLocalTimezone()->getName(),
            'exdates' => [],
            'rdates' => [],
            'recurrence_id' => null,
            'cancelled' => false,
        ];

        // Title/Summary
        if (isset($eventData['SUMMARY'])) {
            $event['title'] = self::decodeIcalText($eventData['SUMMARY']['value']);
        }

        // Description, without the URL, organizer and organization Oveda/eventcally add
        if (isset($eventData['DESCRIPTION'])) {
            $description = self::decodeIcalText($eventData['DESCRIPTION']['value']);
            $organizer = self::decodeIcalText($eventData['X-EVENTCALLY-ORGANIZER']['value'] ?? '');
            $organization = self::decodeIcalText($eventData['X-EVENTCALLY-ORGANIZATION']['value'] ?? '');

            if (isset($eventData['URL']['value']) && $eventData['URL']['value'] !== '') {
                $description = str_replace($eventData['URL']['value'], '', $description);
            }
            if ($organizer !== '') {
                $description = str_replace('Veranstalter: ' . $organizer, '', $description);
            }
            if ($organization !== '') {
                $description = str_replace('Organisation: ' . $organization, '', $description);
            }

            $event['description'] = trim($description);
        }

        // Location
        if (isset($eventData['LOCATION'])) {
            $event['location'] = self::decodeIcalText($eventData['LOCATION']['value']);
        }

        // UID
        if (isset($eventData['UID'])) {
            $event['uid'] = $eventData['UID']['value'];
        }

        if (isset($eventData['RRULE'])) {
            $event['rrule'] = $eventData['RRULE']['value'];
        }

        $event['cancelled'] = strtoupper(trim($eventData['STATUS']['value'] ?? '')) === 'CANCELLED';

        // Start date/time
        if (isset($eventData['DTSTART'])) {
            $dtStart = self::parseIcalDate($eventData['DTSTART']);
            $event['start'] = $dtStart['formatted'];
            $event['start_timestamp'] = $dtStart['timestamp'];
            $event['all_day'] = $dtStart['all_day'];
            $event['timezone'] = $dtStart['timezone'];
        }

        // End date/time, or start + DURATION
        if (isset($eventData['DTEND'])) {
            $dtEnd = self::parseIcalDate($eventData['DTEND']);
            $event['end'] = $dtEnd['formatted'];
            $event['end_timestamp'] = $dtEnd['timestamp'];
        } elseif (isset($eventData['DURATION']) && $event['start_timestamp']) {
            $end = self::addDuration($event['start_timestamp'], $event['timezone'], $eventData['DURATION']['value']);

            if ($end !== null) {
                $event['end_timestamp'] = $end->getTimestamp();
                $event['end'] = $end->setTimezone(self::getLocalTimezone())
                    ->format($event['all_day'] ? 'Y-m-d' : 'Y-m-d H:i');
            }
        }

        // Exceptions and extra dates of a recurring event (each line may hold a list)
        foreach (['EXDATE' => 'exdates', 'RDATE' => 'rdates'] as $property => $key) {
            foreach ($eventData[$property . '#all'] ?? [] as $line) {
                foreach (explode(',', $line['value']) as $value) {
                    // a PERIOD in RDATE ("start/end") counts with its start
                    $value = trim(explode('/', $value)[0]);
                    $date = self::parseIcalDate(['value' => $value, 'params' => $line['params']]);

                    if ($date['timestamp']) {
                        $event[$key][] = $date;
                    }
                }
            }
        }

        // a changed single occurrence of a recurring event (same UID)
        if (isset($eventData['RECURRENCE-ID'])) {
            $event['recurrence_id'] = self::parseIcalDate($eventData['RECURRENCE-ID']);
        }

        return $event;
    }

    /**
     * Parse iCal date/time value
     *
     * @return array{timestamp: int, formatted: string, all_day: bool, timezone: string, midnight: bool}
     */
    private static function parseIcalDate(array $dateData): array
    {
        $value = trim($dateData['value']);
        $params = $dateData['params'] ?? [];
        $timezone = $params['TZID'] ?? null;
        $localTimezone = self::getLocalTimezone();

        $allDay = false;
        $timestamp = 0;
        $formatted = '';
        $zoneName = $localTimezone->getName();

        // Check if it's a date-only value (all-day event)
        if (isset($params['VALUE']) && $params['VALUE'] === 'DATE') {
            $allDay = true;
        }

        // Remove any 'Z' suffix (UTC indicator)
        $isUtc = (substr($value, -1) === 'Z');
        $value = rtrim($value, 'Z');

        if (strlen($value) === 8) {
            // Date only: YYYYMMDD
            $allDay = true;
            $date = DateTime::createFromFormat('!Ymd', $value, $localTimezone);
            if ($date) {
                $date->setTimezone($localTimezone);
                $timestamp = $date->getTimestamp();
                $formatted = $date->format('Y-m-d');
            }
        } elseif (strlen($value) >= 15) {
            // Date and time: YYYYMMDDTHHMMSS
            $dateValue = str_replace('T', '', $value);
            $parseTimezone = $localTimezone;

            if ($isUtc) {
                $parseTimezone = new DateTimeZone('UTC');
            } elseif ($timezone) {
                try {
                    $parseTimezone = new DateTimeZone(trim($timezone, '"'));
                } catch (Exception $e) {
                    $parseTimezone = $localTimezone;
                }
            }

            $date = DateTime::createFromFormat('YmdHis', substr($dateValue, 0, 14), $parseTimezone);

            if ($date) {
                $zoneName = $parseTimezone->getName();

                // Convert to local timezone for display
                $date->setTimezone($localTimezone);

                $timestamp = $date->getTimestamp();
                $formatted = $date->format('Y-m-d H:i');
            }
        }

        return [
            'timestamp' => $timestamp,
            'formatted' => $formatted,
            'all_day' => $allDay,
            'timezone' => $zoneName,
            // 00:00:00 – Oveda writes exceptions of a whole day like that
            'midnight' => strlen($value) >= 15 && substr(str_replace('T', '', $value), 8, 6) === '000000',
        ];
    }

    /**
     * Start + iCal DURATION ("PT1H30M", "P1D", "P2W"), in wall-clock time
     */
    private static function addDuration(int $timestamp, string $zone, string $duration): ?DateTimeImmutable
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', trim($duration), $m)) {
            return null;
        }

        try {
            $start = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($zone));
        } catch (Exception $e) {
            return null;
        }

        $days = (int) ($m[2] ?? 0) * 7 + (int) ($m[3] ?? 0);
        $seconds = (int) ($m[4] ?? 0) * 3600 + (int) ($m[5] ?? 0) * 60 + (int) ($m[6] ?? 0);
        $sign = ($m[1] ?? '') === '-' ? '-' : '+';

        return $start->modify($sign . $days . ' days')->modify($sign . $seconds . ' seconds');
    }

    /**
     * Decode iCal text (handle escaped characters)
     */
    private static function decodeIcalText(string $text): string
    {
        // Decode escaped characters
        $text = str_replace(
            ['\\n', '\\N', '\\,', '\\;', '\\\\'],
            ["\n", "\n", ',', ';', '\\'],
            $text,
        );

        return trim($text);
    }

    /**
     * Filter events by date range
     */
    private static function filterByRange(array $events, string $range): array
    {
        $now = new DateTime('now', self::getLocalTimezone());
        $now->setTime(0, 0, 0);

        $startTimestamp = $now->getTimestamp();

        switch ($range) {
            case 'today':
                $end = clone $now;
                $end->setTime(23, 59, 59);
                $endTimestamp = $end->getTimestamp();

                break;

            case 'week':
                $end = clone $now;
                $end->modify('+7 days');
                $end->setTime(23, 59, 59);
                $endTimestamp = $end->getTimestamp();

                break;

            case 'month':
                $end = clone $now;
                $end->modify('+30 days');
                $end->setTime(23, 59, 59);
                $endTimestamp = $end->getTimestamp();

                break;

            default:
                // Default to week
                $end = clone $now;
                $end->modify('+7 days');
                $endTimestamp = $end->getTimestamp();
        }

        return self::expandEventsForRange($events, $startTimestamp, $endTimestamp);
    }

    /**
     * Expand recurring events into individual occurrences within the active
     * range. Cancelled events are left out; a changed single occurrence
     * (RECURRENCE-ID) replaces the regular one of its series.
     */
    public static function expandEventsForRange(array $events, int $startTimestamp, int $endTimestamp): array
    {
        $expandedEvents = [];
        $changed = [];

        foreach ($events as $event) {
            if (!empty($event['recurrence_id']['timestamp']) && $event['uid'] !== '') {
                $changed[$event['uid']][] = $event['recurrence_id'];
            }
        }

        foreach ($events as $event) {
            if (empty($event['start_timestamp']) || !empty($event['cancelled'])) {
                continue;
            }

            if (empty($event['rrule']) && empty($event['rdates'])) {
                if ($event['start_timestamp'] >= $startTimestamp && $event['start_timestamp'] <= $endTimestamp) {
                    $expandedEvents[] = $event;
                }

                continue;
            }

            if (!empty($event['recurrence_id'])) {
                // a changed occurrence that is itself recurring is not valid iCal; show it once
                if ($event['start_timestamp'] >= $startTimestamp && $event['start_timestamp'] <= $endTimestamp) {
                    $expandedEvents[] = $event;
                }

                continue;
            }

            $exceptions = array_merge($event['exdates'] ?? [], $changed[$event['uid']] ?? []);

            foreach (self::expandRecurringEvent($event, $startTimestamp, $endTimestamp, $exceptions) as $occurrence) {
                $expandedEvents[] = $occurrence;
            }
        }

        return $expandedEvents;
    }

    /**
     * Expand a single recurring event (RRULE and/or RDATE) into concrete
     * occurrences, without the exceptions (EXDATE, changed occurrences).
     */
    private static function expandRecurringEvent(
        array $event,
        int $rangeStartTimestamp,
        int $rangeEndTimestamp,
        array $exceptions = [],
    ): array {
        try {
            $zone = new DateTimeZone($event['timezone'] ?? self::getLocalTimezone()->getName());
        } catch (Exception $e) {
            $zone = self::getLocalTimezone();
        }

        $localTimezone = self::getLocalTimezone();
        $allDay = !empty($event['all_day']);
        $start = (new DateTimeImmutable('@' . $event['start_timestamp']))->setTimezone($allDay ? $localTimezone : $zone);
        $from = (new DateTimeImmutable('@' . $rangeStartTimestamp))->setTimezone($zone);
        $to = (new DateTimeImmutable('@' . $rangeEndTimestamp))->setTimezone($zone);

        $starts = [];
        $rule = empty($event['rrule']) ? null : RecurrenceRule::parse($event['rrule']);
        if ($rule !== null) {
            $starts = RecurrenceRule::occurrences($rule, $start, $from, $to, $allDay);
        } elseif ($start >= $from && $start <= $to) {
            // no or an unreadable RRULE: DTSTART (plus RDATEs) only
            $starts[] = $start;
        }

        foreach ($event['rdates'] ?? [] as $rdate) {
            if ($rdate['timestamp'] >= $rangeStartTimestamp && $rdate['timestamp'] <= $rangeEndTimestamp) {
                $starts[] = (new DateTimeImmutable('@' . $rdate['timestamp']))->setTimezone($start->getTimezone());
            }
        }

        // the length in wall-clock time, so an all-day event stays one day across DST
        $length = null;
        if (!empty($event['end_timestamp']) && $event['end_timestamp'] > $event['start_timestamp']) {
            $end = (new DateTimeImmutable('@' . $event['end_timestamp']))->setTimezone($start->getTimezone());
            $length = (new DateTimeImmutable($start->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))
                ->diff(new DateTimeImmutable($end->format('Y-m-d H:i:s'), new DateTimeZone('UTC')));
        }

        $occurrences = [];
        $seen = [];

        foreach ($starts as $occurrenceStart) {
            $timestamp = $occurrenceStart->getTimestamp();

            if (isset($seen[$timestamp]) || self::isException($occurrenceStart, $exceptions, $allDay)) {
                continue;
            }
            $seen[$timestamp] = true;

            $local = $occurrenceStart->setTimezone($localTimezone);
            $occurrence = $event;
            $occurrence['start_timestamp'] = $timestamp;
            $occurrence['start'] = $local->format($allDay ? 'Y-m-d' : 'Y-m-d H:i');

            if ($length !== null) {
                $wallClockEnd = (new DateTimeImmutable($occurrenceStart->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))
                    ->add($length);
                $occurrenceEnd = new DateTimeImmutable($wallClockEnd->format('Y-m-d H:i:s'), $occurrenceStart->getTimezone());
                $occurrence['end_timestamp'] = $occurrenceEnd->getTimestamp();
                $occurrence['end'] = $occurrenceEnd->setTimezone($localTimezone)->format($allDay ? 'Y-m-d' : 'Y-m-d H:i');
            }

            $occurrences[] = $occurrence;
        }

        usort($occurrences, fn ($a, $b) => $a['start_timestamp'] <=> $b['start_timestamp']);

        return $occurrences;
    }

    /**
     * Whether an occurrence is excluded. Exact matches always count; a date
     * (VALUE=DATE) or a time of 00:00 – how Oveda writes its exceptions –
     * excludes the whole day.
     *
     * @param array<int, array{timestamp: int, all_day: bool, timezone: string, midnight?: bool}> $exceptions
     */
    private static function isException(DateTimeImmutable $occurrence, array $exceptions, bool $allDay): bool
    {
        foreach ($exceptions as $exception) {
            if ($exception['timestamp'] === $occurrence->getTimestamp()) {
                return true;
            }

            if ($allDay || !empty($exception['all_day']) || !empty($exception['midnight'])) {
                try {
                    $zone = new DateTimeZone($exception['timezone'] ?? self::getLocalTimezone()->getName());
                } catch (Exception $e) {
                    $zone = self::getLocalTimezone();
                }

                $day = (new DateTimeImmutable('@' . $exception['timestamp']))->setTimezone($zone)->format('Y-m-d');

                if ($occurrence->setTimezone($zone)->format('Y-m-d') === $day) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Format event for display
     */
    public static function formatEventForDisplay(array $event): array
    {

        $displayEvent = [
            'title' => $event['title'],
            'location' => $event['location'],
            'description' => $event['description'],
            'start_timestamp' => $event['start_timestamp'] ?? null,
            'end_timestamp' => $event['end_timestamp'] ?? null,
            'all_day' => $event['all_day'] ?? false,
        ];

        if ($event['all_day']) {
            $displayEvent['date'] = self::formatDate($event['start']);
            $displayEvent['time'] = 'Ganztägig';
        } else {
            $displayEvent['date'] = self::formatDate($event['start']);
            $displayEvent['time'] = self::formatTime($event['start']);

            if ($event['end']) {
                $displayEvent['end_time'] = self::formatTime($event['end']);
            }
        }

        return $displayEvent;
    }

    /**
     * Format date for display
     */
    private static function formatDate(string $dateString): string
    {
        if (empty($dateString)) {
            return '';
        }

        $date = new DateTime($dateString, self::getLocalTimezone());

        return $date->format('Y-m-d');
    }

    /**
     * Format time for display
     */
    private static function formatTime(string $dateString): string
    {
        if (empty($dateString) || strlen($dateString) <= 10) {
            return '';
        }

        $date = new DateTime($dateString, self::getLocalTimezone());

        return $date->format('H:i'); // 24-hour format, e.g., "14:30"
    }
}

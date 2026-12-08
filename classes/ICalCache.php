<?php

/**
 * Cache for external iCal feeds.
 *
 * A feed is fetched again at the earliest after FRESH_MINUTES. If the fetch
 * fails, the last good copy is used for up to STALE_DAYS, and the source is
 * not asked again for RETRY_MINUTES – so a slow or broken calendar server
 * no longer slows down every content request of the players.
 */
class ICalCache
{
    public const FRESH_MINUTES = 15;
    public const STALE_DAYS = 7;
    public const RETRY_MINUTES = 5;

    /**
     * Replaces the HTTP fetch in tests: fn (string $url): ?string
     *
     * @var callable|null
     */
    public static $fetcher = null;

    private static function cache()
    {
        return kirby()->cache('gs-mmh.gs-mmh-signage-plugin.ical');
    }

    /**
     * The feed as text plus the time it was fetched; null if it never could
     * be fetched (or the last copy is older than STALE_DAYS).
     *
     * @param callable $fetch fn (string $url): ?string
     * @return array{data: string, fetched: int}|null
     */
    public static function get(string $url, callable $fetch, ?int $now = null): ?array
    {
        $now ??= time();
        $cache = self::cache();
        $key = sha1($url);
        $entry = $cache->get($key);
        $valid = is_array($entry) && is_string($entry['data'] ?? null) && is_int($entry['fetched'] ?? null);

        if ($valid && $now - $entry['fetched'] < self::FRESH_MINUTES * 60) {
            return $entry;
        }

        if ($cache->get($key . '-failed') === null) {
            $data = (self::$fetcher ?? $fetch)($url);

            if (is_string($data) && str_contains($data, 'BEGIN:VCALENDAR')) {
                $entry = ['data' => $data, 'fetched' => $now];
                $cache->set($key, $entry, self::STALE_DAYS * 24 * 60);

                return $entry;
            }

            $cache->set($key . '-failed', true, self::RETRY_MINUTES);
        }

        return $valid && $now - $entry['fetched'] < self::STALE_DAYS * 86400 ? $entry : null;
    }

    /**
     * Revision part: changes when the feed content changes and once a day
     * (ranges like "today" or "this week" move on with the date).
     */
    public static function revision(string $url, callable $fetch, ?int $now = null): string
    {
        $entry = self::get($url, $fetch, $now);

        return date('Y-m-d', $now ?? time()) . ':' . ($entry !== null ? sha1($entry['data']) : 'none');
    }
}

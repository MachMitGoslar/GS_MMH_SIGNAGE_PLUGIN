<?php

/**
 * Connection state of the signage players.
 *
 * - ETag handling for the content endpoint (the content revision is the
 *   ETag, an unchanged revision is answered with 304).
 * - "Last seen" per screen and device, kept in the Kirby cache – never in
 *   the content folder, so the git-content plugin does not commit it.
 */
class PlayerSync
{
    /**
     * Devices not seen for this many days are dropped from the list.
     */
    public const FORGET_DAYS = 30;

    /**
     * A device counts as connected if it was seen within this many seconds.
     */
    public const ONLINE_SECONDS = 120;

    public const PUBLIC_DEVICE = 'public';

    public static function etag(string $revision): string
    {
        return '"' . $revision . '"';
    }

    /**
     * Does an If-None-Match header name the given revision?
     */
    public static function etagMatches(?string $header, string $revision): bool
    {
        if ($header === null || trim($header) === '' || $revision === '') {
            return false;
        }

        foreach (explode(',', $header) as $tag) {
            $tag = trim($tag);
            if ($tag === '*') {
                return true;
            }
            if (str_starts_with($tag, 'W/')) {
                $tag = substr($tag, 2);
            }
            if (trim($tag, '"') === $revision) {
                return true;
            }
        }

        return false;
    }

    private static function cache()
    {
        return kirby()->cache('gs-mmh.gs-mmh-signage-plugin.devices');
    }

    /**
     * Normalises a device id from the player (UUID); unknown = public player.
     */
    public static function deviceKey(?string $uuid): string
    {
        $uuid = trim((string) $uuid);

        return preg_match('/^[A-Za-z0-9\-]{8,64}$/', $uuid) === 1 ? $uuid : self::PUBLIC_DEVICE;
    }

    /**
     * A player reached the server. $offlineSeconds is how long it had no
     * connection before (sent once after an outage).
     */
    public static function touch(string $screenSlug, ?string $uuid, ?int $offlineSeconds = null, ?int $now = null): void
    {
        $now ??= time();
        $devices = self::devices($screenSlug, $now);
        $key = self::deviceKey($uuid);
        $device = $devices[$key] ?? [];

        $device['last_seen'] = $now;
        if ($offlineSeconds !== null && $offlineSeconds > 0) {
            $device['last_outage'] = [
                'from' => $now - $offlineSeconds,
                'to' => $now,
            ];
        }

        $devices[$key] = $device;
        self::cache()->set(self::cacheKey($screenSlug), $devices);
    }

    /**
     * @return array<string, array{last_seen: int, last_outage?: array{from: int, to: int}}>
     */
    public static function devices(string $screenSlug, ?int $now = null): array
    {
        $now ??= time();
        $devices = self::cache()->get(self::cacheKey($screenSlug));

        if (!is_array($devices)) {
            return [];
        }

        return array_filter(
            $devices,
            fn ($device) => is_array($device)
                && is_int($device['last_seen'] ?? null)
                && $now - $device['last_seen'] < self::FORGET_DAYS * 86400,
        );
    }

    /**
     * Text for the panel (info field of the screen).
     *
     * @param array<string, string> $labels device uuid => label
     */
    public static function statusText(string $screenSlug, array $labels = [], ?int $now = null): string
    {
        $now ??= time();
        $devices = self::devices($screenSlug, $now);

        if ($devices === []) {
            return 'Noch kein Gerät hat sich gemeldet.';
        }

        uasort($devices, fn ($a, $b) => $b['last_seen'] <=> $a['last_seen']);

        $lines = [];
        foreach ($devices as $key => $device) {
            $name = $key === self::PUBLIC_DEVICE
                ? 'Player ohne Zugriffskontrolle'
                : ($labels[$key] ?? 'Gerät ' . substr($key, 0, 8));
            $online = $now - $device['last_seen'] < self::ONLINE_SECONDS;

            $line = '- **' . $name . ':** '
                . ($online ? 'verbunden' : 'zuletzt verbunden ' . self::ago($now - $device['last_seen']))
                . ' (' . self::formatTime($device['last_seen']) . ')';

            if (isset($device['last_outage'])) {
                $outage = $device['last_outage'];
                $line .= ' · letzter Ausfall ' . self::formatTime($outage['from'])
                    . ' bis ' . date('H:i', $outage['to'])
                    . ' (' . self::duration($outage['to'] - $outage['from']) . ')';
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    public static function ago(int $seconds): string
    {
        return 'vor ' . self::duration($seconds);
    }

    public static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return match (true) {
            $seconds < 60 => $seconds . ' Sek.',
            $seconds < 3600 => intdiv($seconds, 60) . ' Min.',
            $seconds < 86400 => intdiv($seconds, 3600) . ' Std. ' . intdiv($seconds % 3600, 60) . ' Min.',
            default => intdiv($seconds, 86400) . ' Tg. ' . intdiv($seconds % 86400, 3600) . ' Std.',
        };
    }

    private static function formatTime(int $timestamp): string
    {
        return date('d.m. H:i', $timestamp);
    }

    private static function cacheKey(string $screenSlug): string
    {
        return 'screen-' . preg_replace('/[^A-Za-z0-9_\-]/', '', $screenSlug);
    }
}

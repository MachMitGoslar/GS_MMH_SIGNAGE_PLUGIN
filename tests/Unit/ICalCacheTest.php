<?php

use Kirby\Cms\App;
use PHPUnit\Framework\TestCase;

class ICalCacheTest extends TestCase
{
    private const URL = 'https://calendar.test/feed.ics';
    private const FEED = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nSUMMARY:Test\nEND:VEVENT\nEND:VCALENDAR";

    private int $calls = 0;

    protected function setUp(): void
    {
        $tmp = sys_get_temp_dir() . '/gs-mmh-signage-plugin-phpunit';
        new App([
            'roots' => ['index' => $tmp, 'cache' => $tmp . '/cache'],
            'urls' => ['index' => 'https://mmh.test'],
            'options' => ['cache.gs-mmh.gs-mmh-signage-plugin.ical' => true],
        ]);

        kirby()->cache('gs-mmh.gs-mmh-signage-plugin.ical')->flush();
        $this->calls = 0;
    }

    protected function tearDown(): void
    {
        ICalCache::$fetcher = null;
        App::destroy();
    }

    private function answer(?string $data): callable
    {
        return function () use ($data) {
            $this->calls++;

            return $data;
        };
    }

    public function testFreshFeedIsFetchedOnlyOnce(): void
    {
        $now = time();

        $first = ICalCache::get(self::URL, $this->answer(self::FEED), $now);
        $second = ICalCache::get(self::URL, $this->answer(self::FEED), $now + 60);

        $this->assertSame(self::FEED, $first['data']);
        $this->assertSame($first, $second);
        $this->assertSame(1, $this->calls);
    }

    public function testStaleFeedIsFetchedAgain(): void
    {
        $now = time();
        ICalCache::get(self::URL, $this->answer(self::FEED), $now);

        $newer = str_replace('Test', 'Neu', self::FEED);
        $entry = ICalCache::get(self::URL, $this->answer($newer), $now + ICalCache::FRESH_MINUTES * 60 + 1);

        $this->assertSame($newer, $entry['data']);
        $this->assertSame(2, $this->calls);
    }

    public function testFailedFetchKeepsLastGoodCopy(): void
    {
        $now = time();
        ICalCache::get(self::URL, $this->answer(self::FEED), $now);

        $later = $now + ICalCache::FRESH_MINUTES * 60 + 1;
        $entry = ICalCache::get(self::URL, $this->answer(null), $later);

        $this->assertSame(self::FEED, $entry['data']);
        $this->assertSame($now, $entry['fetched']);
    }

    public function testFailureIsNotRetriedImmediately(): void
    {
        $now = time();

        $this->assertNull(ICalCache::get(self::URL, $this->answer(null), $now));
        $this->assertNull(ICalCache::get(self::URL, $this->answer(self::FEED), $now + 10));
        $this->assertSame(1, $this->calls);
    }

    public function testNonCalendarAnswerCountsAsFailure(): void
    {
        $this->assertNull(ICalCache::get(self::URL, $this->answer('<html>502 Bad Gateway</html>')));
    }

    public function testCopyOlderThanStaleDaysIsDropped(): void
    {
        $now = time();
        ICalCache::get(self::URL, $this->answer(self::FEED), $now);

        $this->assertNull(ICalCache::get(self::URL, $this->answer(null), $now + ICalCache::STALE_DAYS * 86400 + 1));
    }

    public function testRevisionChangesWithContentAndDay(): void
    {
        $now = strtotime('2026-12-08 10:00:00');
        $base = ICalCache::revision(self::URL, $this->answer(self::FEED), $now);

        $this->assertSame($base, ICalCache::revision(self::URL, $this->answer(self::FEED), $now + 60));

        $later = $now + ICalCache::FRESH_MINUTES * 60 + 1;
        $changed = ICalCache::revision(self::URL, $this->answer(str_replace('Test', 'Neu', self::FEED)), $later);
        $this->assertNotSame($base, $changed);

        $nextDay = ICalCache::revision(self::URL, $this->answer(null), $later + 86400);
        $this->assertNotSame($changed, $nextDay);
    }
}

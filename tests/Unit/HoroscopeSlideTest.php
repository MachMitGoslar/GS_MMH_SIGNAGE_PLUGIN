<?php

use Kirby\Cms\App;
use Kirby\Cms\Page;
use PHPUnit\Framework\TestCase;

class HoroscopeSlideTest extends TestCase
{
    private int $calls = 0;

    protected function setUp(): void
    {
        // own instance: other tests destroy the one from the bootstrap
        $tmp = sys_get_temp_dir() . '/gs-mmh-signage-plugin-phpunit';
        new App([
            'roots' => ['index' => $tmp, 'cache' => $tmp . '/cache'],
            'urls' => ['index' => 'https://mmh.test'],
            'options' => ['cache.gs-mmh.gs-mmh-signage-plugin.horoscope' => true],
        ]);

        kirby()->cache('gs-mmh.gs-mmh-signage-plugin.horoscope')->flush();
        $this->calls = 0;
    }

    protected function tearDown(): void
    {
        HoroscopeSlide::$fetcher = null;
        App::destroy();
    }

    private function answer(?array $response): void
    {
        HoroscopeSlide::$fetcher = function () use ($response) {
            $this->calls++;

            return $response;
        };
    }

    private function sign(string $key, int $order, string $text = 'Ein guter Tag.'): array
    {
        return [
            'span' => '21.03. - 20.04.',
            'sign' => $key,
            'german' => 'Widder',
            'goslar' => 'Röhrender Rammelsberg',
            'order' => $order,
            'text' => $text,
            'attributes' => ['freude' => 6, 'glueck' => 12, 'energie' => -1, 'motivation' => '7'],
        ];
    }

    private function slide(array $content = []): Page
    {
        return new Page([
            'slug' => 'horoskope',
            'template' => 'slide',
            'content' => array_merge(['slide_type' => 'horoscope'], $content),
        ]);
    }

    public function testNormalizeSortsSignsAndClampsAttributes(): void
    {
        $feed = HoroscopeSlide::normalize([
            'date' => '2026-12-07',
            'signs' => [$this->sign('taurus', 2), $this->sign('aries', 1)],
        ]);

        $this->assertSame('2026-12-07', $feed['date']);
        $this->assertSame(['aries', 'taurus'], array_column($feed['signs'], 'sign'));
        $this->assertSame('Röhrender Rammelsberg', $feed['signs'][0]['name']);
        $this->assertSame(
            [
                ['label' => 'Freude', 'value' => 6],
                ['label' => 'Glück', 'value' => 8],
                ['label' => 'Energie', 'value' => 0],
                ['label' => 'Motivation', 'value' => 7],
            ],
            $feed['signs'][0]['attributes'],
        );
    }

    public function testNormalizeSkipsUnknownOrEmptySigns(): void
    {
        $feed = HoroscopeSlide::normalize(['signs' => [
            $this->sign('ophiuchus', 1),
            $this->sign('leo', 5, '   '),
            'kaputt',
            $this->sign('virgo', 6),
        ]]);

        $this->assertSame(['virgo'], array_column($feed['signs'], 'sign'));
        $this->assertNull(HoroscopeSlide::normalize(['signs' => []]));
        $this->assertNull(HoroscopeSlide::normalize(null));
    }

    public function testFeedIsFetchedOnlyOnceADay(): void
    {
        $this->answer(['date' => date('Y-m-d'), 'signs' => [$this->sign('aries', 1)]]);

        HoroscopeSlide::feed();
        HoroscopeSlide::feed();

        $this->assertSame(1, $this->calls);
    }

    public function testLastGoodFeedStaysWhenTheWebhookFails(): void
    {
        $cache = kirby()->cache('gs-mmh.gs-mmh-signage-plugin.horoscope');
        $yesterday = HoroscopeSlide::normalize(['date' => '2026-12-06', 'signs' => [$this->sign('aries', 1)]]);
        $cache->set('last', ['fetched' => '2026-12-06', 'feed' => $yesterday]);
        $this->answer(null);

        $this->assertSame('2026-12-06', HoroscopeSlide::feed()['date']);
        // no new attempt right after a failure
        HoroscopeSlide::feed();
        $this->assertSame(1, $this->calls);
    }

    public function testWithoutAnyFeedThereIsNoData(): void
    {
        $this->answer(['error' => 'down']);

        $this->assertNull(HoroscopeSlide::data($this->slide()));
        $this->assertSame('', HoroscopeSlide::revision($this->slide()));
    }

    public function testDataForThePlayer(): void
    {
        $this->answer(['date' => '2026-12-07', 'signs' => [$this->sign('aries', 1)]]);

        $data = HoroscopeSlide::data($this->slide([
            'horoscope_signs_per_round' => '3',
            'horoscope_seconds_per_sign' => '25',
            'horoscope_qr_link' => 'https://example.org/app',
        ]));

        $this->assertSame('Montag, 7. Dezember', $data['date_label']);
        $this->assertSame(3, $data['signs_per_round']);
        $this->assertSame(25, $data['seconds_per_sign']);
        $this->assertStringEndsWith('/assets/pngs/hk_rammelberg.png', $data['signs'][0]['image']);
        $this->assertStringStartsWith('<svg', $data['qr']);
        $this->assertSame(HoroscopeSlide::DEFAULT_QR_TITLE, $data['qr_title']);
        $this->assertSame('2026-12-07', HoroscopeSlide::revision($this->slide()));
    }

    public function testAppAdvertCanBeSwitchedOff(): void
    {
        $slide = $this->slide(['horoscope_qr' => 'false', 'horoscope_qr_link' => 'https://example.org/app']);

        $this->assertNull(HoroscopeSlide::qrCode($slide));
    }

    public function testDurationCoversTheSignsOfOnePass(): void
    {
        $slide = $this->slide(['horoscope_signs_per_round' => '2', 'horoscope_seconds_per_sign' => '30']);

        $this->assertSame(62, DurationCalculator::calculate($slide));
        // limits: at most 4 signs, 10 to 60 seconds each
        $this->assertSame(4, HoroscopeSlide::signsPerRound($this->slide(['horoscope_signs_per_round' => '9'])));
        $this->assertSame(10, HoroscopeSlide::secondsPerSign($this->slide(['horoscope_seconds_per_sign' => '2'])));
    }
}

<?php

use Kirby\Http\Remote;
use Kirby\Image\QrCode;

/**
 * Horoscope slide
 *
 * Helpers for the "horoscope" slide type: the daily Goslarer Horoskope from
 * the n8n webhook (the same source as the app page /app/horoskope of the web
 * plugin). The feed is fetched once a day and cached; if the webhook fails,
 * the last good feed is shown. The player shows a few signs per pass and
 * continues with the next ones in the following pass.
 *
 * @package GS\MMH\Signage
 */
class HoroscopeSlide
{
    public const SLIDE_TYPE = 'horoscope';

    public const DEFAULT_URL = 'https://n8n.stuffdev.de/webhook/goslar-horoscopes';

    public const DEFAULT_SIGNS_PER_ROUND = 2;
    public const DEFAULT_SECONDS_PER_SIGN = 30;

    /**
     * Seconds for fading in the first sign
     */
    public const INTRO_SECONDS = 2;

    /**
     * After a failed fetch the webhook is asked again at the earliest after this many minutes
     */
    public const RETRY_MINUTES = 10;

    public const ATTRIBUTE_MAX = 8;

    /** API field name => label */
    public const ATTRIBUTES = [
        'freude' => 'Freude',
        'glueck' => 'Glück',
        'energie' => 'Energie',
        'gesundheit' => 'Gesundheit',
        'motivation' => 'Motivation',
    ];

    /** API sign => picture of the Goslar sign (public/assets/pngs of the site) */
    public const IMAGES = [
        'aries' => 'hk_rammelberg.png',
        'taurus' => 'hk_bergknappe.png',
        'gemini' => 'hk_haendler.png',
        'cancer' => 'hk_weberin.png',
        'leo' => 'hk_kaiser.png',
        'virgo' => 'hk_kloserschuelerin.png',
        'libra' => 'hk_ratsherr.png',
        'scorpio' => 'hk_erzgaenger.png',
        'sagittarius' => 'hk_fernhaendlerin.png',
        'capricorn' => 'hk_zinngiesser.png',
        'aquarius' => 'hk_muellerin.png',
        'pisces' => 'hk_teichgraefin.png',
    ];

    public const DEFAULT_QR_TITLE = 'Dein Sternzeichen nicht dabei? Mehr in der Goslar App!';
    public const DEFAULT_QR_TEXT = 'Hier QR-Code scannen';

    /**
     * Replaces the webhook call in tests: fn (string $url): ?array
     *
     * @var callable|null
     */
    public static $fetcher = null;

    public static function isHoroscope($page): bool
    {
        return $page !== null
            && $page->intendedTemplate()->name() === 'slide'
            && $page->slide_type()->value() === self::SLIDE_TYPE;
    }

    public static function signsPerRound($slide): int
    {
        $value = $slide->horoscope_signs_per_round()->toInt();

        return $value > 0 ? min($value, 4) : self::DEFAULT_SIGNS_PER_ROUND;
    }

    public static function secondsPerSign($slide): int
    {
        $value = $slide->horoscope_seconds_per_sign()->toInt();

        return $value > 0 ? max(10, min($value, 60)) : self::DEFAULT_SECONDS_PER_SIGN;
    }

    public static function duration($slide): int
    {
        return self::signsPerRound($slide) * self::secondsPerSign($slide) + self::INTRO_SECONDS;
    }

    private static function cache()
    {
        return kirby()->cache('gs-mmh.gs-mmh-signage-plugin.horoscope');
    }

    /**
     * Today's horoscopes: from the cache, else from the webhook, else the last
     * good feed. Null if there never was one.
     *
     * @return array{date: string, signs: array<int, array>}|null
     */
    public static function feed(): ?array
    {
        $cache = self::cache();
        $today = date('Y-m-d');
        $last = $cache->get('last');

        if (is_array($last) && ($last['fetched'] ?? null) === $today) {
            return $last['feed'];
        }

        if ($cache->get('failed') === null) {
            $feed = self::normalize(self::fetch());

            if ($feed !== null) {
                $cache->set('last', ['fetched' => $today, 'feed' => $feed]);
                $last = ['fetched' => $today, 'feed' => $feed];
            } else {
                $cache->set('failed', true, self::RETRY_MINUTES);
            }
        }

        return is_array($last) ? $last['feed'] : null;
    }

    private static function fetch(): ?array
    {
        $url = (string) option('gs-mmh.gs-mmh-signage-plugin.horoscope.url', self::DEFAULT_URL);

        if (self::$fetcher !== null) {
            return (self::$fetcher)($url);
        }

        try {
            $response = Remote::get($url, ['timeout' => 10]);

            return $response->code() === 200 ? $response->json() : null;
        } catch (Throwable $e) {
            error_log('HoroscopeSlide: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * The webhook answer as player data: signs in their order (aries → pisces),
     * attributes clamped to 0..8. Null if it contains no usable sign.
     *
     * @return array{date: string, signs: array<int, array>}|null
     */
    public static function normalize(?array $response): ?array
    {
        $signs = [];

        foreach ((array) ($response['signs'] ?? []) as $index => $sign) {
            $key = is_array($sign) ? (string) ($sign['sign'] ?? '') : '';
            $text = is_array($sign) ? trim((string) ($sign['text'] ?? '')) : '';

            if (!isset(self::IMAGES[$key]) || $text === '') {
                continue;
            }

            $attributes = [];
            $source = is_array($sign['attributes'] ?? null) ? $sign['attributes'] : [];
            foreach (self::ATTRIBUTES as $field => $label) {
                if (isset($source[$field]) && is_numeric($source[$field])) {
                    $attributes[] = [
                        'label' => $label,
                        'value' => max(0, min(self::ATTRIBUTE_MAX, (int) $source[$field])),
                    ];
                }
            }

            $signs[] = [
                'order' => is_numeric($sign['order'] ?? null) ? (int) $sign['order'] : (int) $index + 1,
                'sign' => $key,
                'name' => trim((string) ($sign['goslar'] ?? '')),
                'zodiac' => trim((string) ($sign['german'] ?? '')),
                'span' => trim((string) ($sign['span'] ?? '')),
                'text' => $text,
                'attributes' => $attributes,
            ];
        }

        if ($signs === []) {
            return null;
        }

        usort($signs, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        $timestamp = strtotime((string) ($response['date'] ?? '')) ?: time();

        return [
            'date' => date('Y-m-d', $timestamp),
            'signs' => array_map(function (array $sign): array {
                unset($sign['order']);

                return $sign;
            }, $signs),
        ];
    }

    /**
     * Data for the player (JSON), null without horoscopes. Texts are raw;
     * the player escapes them.
     */
    public static function data($slide): ?array
    {
        $feed = self::feed();

        if ($feed === null) {
            return null;
        }

        $signs = array_map(function (array $sign): array {
            $sign['image'] = url('assets/pngs/' . self::IMAGES[$sign['sign']]);

            return $sign;
        }, $feed['signs']);

        return [
            'date' => $feed['date'],
            'date_label' => self::dateLabel($feed['date']),
            'attribute_max' => self::ATTRIBUTE_MAX,
            'signs_per_round' => self::signsPerRound($slide),
            'seconds_per_sign' => self::secondsPerSign($slide),
            'signs' => $signs,
            'qr' => self::qrCode($slide),
            'qr_title' => $slide->horoscope_qr_title()->or(self::DEFAULT_QR_TITLE)->value(),
            'qr_text' => $slide->horoscope_qr_text()->or(self::DEFAULT_QR_TEXT)->value(),
        ];
    }

    /**
     * "Montag, 7. Dezember"
     */
    public static function dateLabel(string $date): string
    {
        $days = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
        $months = [
            'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
            'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember',
        ];
        $timestamp = strtotime($date) ?: time();

        return $days[(int) date('w', $timestamp)] . ', ' . date('j', $timestamp) . '. '
            . $months[(int) date('n', $timestamp) - 1];
    }

    /**
     * QR code (SVG markup) for the app advert: the panel link, else the site's
     * page about the Goslar apps. Null if the advert is switched off or there is no link.
     */
    public static function qrCode($slide): ?string
    {
        if ($slide->horoscope_qr()->isNotEmpty() && $slide->horoscope_qr()->toBool() === false) {
            return null;
        }

        $url = $slide->horoscope_qr_link()->toUrl() ?: page('goslar-apps')?->url();

        if (empty($url)) {
            return null;
        }

        return (new QrCode($url))->toSvg(null, '#10100f', '#ffffff', 1);
    }

    /**
     * Revision part so screens reload when the horoscopes of a new day arrive.
     */
    public static function revision($slide): string
    {
        if (!self::isHoroscope($slide)) {
            return '';
        }

        return self::feed()['date'] ?? '';
    }
}

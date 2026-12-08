<?php

use Kirby\Cms\App;
use PHPUnit\Framework\TestCase;

class PlayerSyncTest extends TestCase
{
    protected function setUp(): void
    {
        $tmp = sys_get_temp_dir() . '/gs-mmh-signage-plugin-phpunit';
        new App([
            'roots' => ['index' => $tmp, 'cache' => $tmp . '/cache'],
            'urls' => ['index' => 'https://mmh.test'],
            'options' => ['cache.gs-mmh.gs-mmh-signage-plugin.devices' => true],
        ]);

        kirby()->cache('gs-mmh.gs-mmh-signage-plugin.devices')->flush();
    }

    protected function tearDown(): void
    {
        App::destroy();
    }

    public function testEtagMatches(): void
    {
        $this->assertSame('"abc"', PlayerSync::etag('abc'));
        $this->assertTrue(PlayerSync::etagMatches('"abc"', 'abc'));
        $this->assertTrue(PlayerSync::etagMatches('W/"abc"', 'abc'));
        $this->assertTrue(PlayerSync::etagMatches('"x", "abc"', 'abc'));
        $this->assertTrue(PlayerSync::etagMatches('*', 'abc'));
        $this->assertFalse(PlayerSync::etagMatches('"abd"', 'abc'));
        $this->assertFalse(PlayerSync::etagMatches(null, 'abc'));
        $this->assertFalse(PlayerSync::etagMatches('', 'abc'));
        $this->assertFalse(PlayerSync::etagMatches('"abc"', ''));
    }

    public function testDeviceKey(): void
    {
        $uuid = '1b4e28ba-2fa1-11d2-883f-0016d3cca427';
        $this->assertSame($uuid, PlayerSync::deviceKey($uuid));
        $this->assertSame(PlayerSync::PUBLIC_DEVICE, PlayerSync::deviceKey(null));
        $this->assertSame(PlayerSync::PUBLIC_DEVICE, PlayerSync::deviceKey('../../etc'));
    }

    public function testTouchRecordsLastSeenAndOutage(): void
    {
        $now = 1_800_000_000;
        PlayerSync::touch('lobby', 'device-0001', null, $now);
        PlayerSync::touch('lobby', 'device-0001', 600, $now + 900);

        $device = PlayerSync::devices('lobby', $now + 900)['device-0001'];

        $this->assertSame($now + 900, $device['last_seen']);
        $this->assertSame(['from' => $now + 300, 'to' => $now + 900], $device['last_outage']);
    }

    public function testOutageIsKeptOnLaterContacts(): void
    {
        $now = 1_800_000_000;
        PlayerSync::touch('lobby', 'device-0001', 120, $now);
        PlayerSync::touch('lobby', 'device-0001', null, $now + 15);

        $this->assertSame($now - 120, PlayerSync::devices('lobby', $now + 15)['device-0001']['last_outage']['from']);
    }

    public function testOldDevicesAreForgotten(): void
    {
        $now = 1_800_000_000;
        PlayerSync::touch('lobby', 'device-0001', null, $now);

        $this->assertSame([], PlayerSync::devices('lobby', $now + PlayerSync::FORGET_DAYS * 86400 + 1));
    }

    public function testStatusText(): void
    {
        $now = 1_800_000_000;

        $this->assertSame('Noch kein Gerät hat sich gemeldet.', PlayerSync::statusText('lobby', [], $now));

        PlayerSync::touch('lobby', 'device-0001', null, $now - 30);
        PlayerSync::touch('lobby', 'device-0002', 1200, $now - 3600);

        $text = PlayerSync::statusText('lobby', ['device-0001' => 'Foyer'], $now);
        $lines = explode("\n", $text);

        $this->assertStringContainsString('**Foyer:** verbunden', $lines[0]);
        $this->assertStringContainsString('**Gerät device-0:** zuletzt verbunden vor 1 Std. 0 Min.', $lines[1]);
        $this->assertStringContainsString('letzter Ausfall', $lines[1]);
        $this->assertStringContainsString('(20 Min.)', $lines[1]);
    }

    public function testDuration(): void
    {
        $this->assertSame('45 Sek.', PlayerSync::duration(45));
        $this->assertSame('5 Min.', PlayerSync::duration(300));
        $this->assertSame('2 Std. 30 Min.', PlayerSync::duration(9000));
        $this->assertSame('3 Tg. 4 Std.', PlayerSync::duration(3 * 86400 + 4 * 3600));
    }
}

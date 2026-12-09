const test = require('node:test');
const assert = require('node:assert/strict');
const offline = require('../../assets/js/signage-offline.js');

test('backoff grows from 5 s up to 5 min', () => {
  const noJitter = { random: () => 0.5 };

  assert.equal(offline.backoffDelay(0, noJitter), 0);
  assert.equal(offline.backoffDelay(1, noJitter), 5000);
  assert.equal(offline.backoffDelay(2, noJitter), 10000);
  assert.equal(offline.backoffDelay(3, noJitter), 20000);
  assert.equal(offline.backoffDelay(20, noJitter), 300000);
});

test('backoff jitter stays within ±20 % and below the maximum', () => {
  assert.equal(offline.backoffDelay(1, { random: () => 0 }), 4000);
  assert.equal(offline.backoffDelay(1, { random: () => 1 }), 6000);
  assert.equal(offline.backoffDelay(20, { random: () => 1 }), 300000);
});

test('collects same-origin media and asset urls only', () => {
  const origin = 'https://mmh.test';
  const urls = offline.collectAssetUrls(
    {
      background: {
        image: { url: 'https://mmh.test/media/pages/a/1234-1/bild.jpg' },
      },
      slides: [
        { video: { url: '/media/pages/b/5678-1/film.mp4' } },
        {
          horoscope: {
            signs: [{ image: 'https://mmh.test/assets/pngs/hk_kaiser.png' }],
            qr: '<svg/>',
          },
        },
        { canva: { embed_url: 'https://www.canva.com/design/x/view?embed' } },
        { calendar: { events: [{ url: 'https://mmh.test/termine/x' }] } },
        { text: 'media/kein-pfad.jpg' },
      ],
      duplicate: 'https://mmh.test/media/pages/a/1234-1/bild.jpg',
    },
    origin
  );

  assert.deepEqual(urls.sort(), [
    'https://mmh.test/assets/pngs/hk_kaiser.png',
    'https://mmh.test/media/pages/a/1234-1/bild.jpg',
    'https://mmh.test/media/pages/b/5678-1/film.mp4',
  ]);
});

test('active times follow the PHP rules', () => {
  // 2026-12-08 is a Tuesday
  const at = time => new Date(`2026-12-08T${time}:00`);
  const weekdays = [
    { days: ['mon', 'tue', 'wed', 'thu', 'fri'], start: '08:00', end: '18:00' },
  ];

  assert.equal(offline.isWithinActiveTimes(weekdays, at('07:59')), false);
  assert.equal(offline.isWithinActiveTimes(weekdays, at('08:00')), true);
  assert.equal(offline.isWithinActiveTimes(weekdays, at('17:59')), true);
  assert.equal(offline.isWithinActiveTimes(weekdays, at('18:00')), false);
  assert.equal(
    offline.isWithinActiveTimes(
      [{ days: ['sat'], start: '08:00', end: '18:00' }],
      at('10:00')
    ),
    false
  );
  assert.equal(
    offline.isWithinActiveTimes(
      [{ days: [], start: '08:00', end: '18:00' }],
      at('10:00')
    ),
    true
  );
});

test('active times over midnight, without times and without ranges', () => {
  const night = [{ days: [], start: '22:00', end: '02:00' }];

  assert.equal(
    offline.isWithinActiveTimes(night, new Date('2026-12-08T23:30:00')),
    true
  );
  assert.equal(
    offline.isWithinActiveTimes(night, new Date('2026-12-08T01:30:00')),
    true
  );
  assert.equal(
    offline.isWithinActiveTimes(night, new Date('2026-12-08T12:00:00')),
    false
  );
  assert.equal(
    offline.isWithinActiveTimes([{ days: [], start: '', end: '' }], new Date()),
    false
  );
  assert.equal(offline.isWithinActiveTimes([], new Date()), false);
  assert.equal(offline.isWithinActiveTimes(null, new Date()), true);
});

test('only events that have not ended stay', () => {
  const now = Date.parse('2026-12-08T12:00:00Z');
  const s = iso => Date.parse(iso) / 1000;
  const events = [
    {
      title: 'vorbei',
      start_timestamp: s('2026-12-08T09:00:00Z'),
      end_timestamp: s('2026-12-08T10:00:00Z'),
    },
    {
      title: 'läuft',
      start_timestamp: s('2026-12-08T11:00:00Z'),
      end_timestamp: s('2026-12-08T13:00:00Z'),
    },
    { title: 'ohne Ende', start_timestamp: s('2026-12-08T11:30:00Z') },
    {
      title: 'ganztägig',
      start_timestamp: s('2026-12-08T00:00:00Z'),
      all_day: true,
    },
    { title: 'ohne Zeit' },
  ];

  assert.deepEqual(
    offline.upcomingEvents(events, now).map(event => event.title),
    ['läuft', 'ohne Ende', 'ganztägig', 'ohne Zeit']
  );
  assert.deepEqual(offline.upcomingEvents(undefined, now), []);
});

test('slides that need the internet or are outdated are not played offline', () => {
  const today = new Date('2026-12-08T10:00:00');

  assert.equal(offline.isPlayableOffline({ type: 'template' }, today), true);
  assert.equal(offline.isPlayableOffline({ type: 'canva' }, today), false);
  assert.equal(
    offline.isPlayableOffline(
      { type: 'video', video: { source: 'upload' } },
      today
    ),
    true
  );
  assert.equal(
    offline.isPlayableOffline(
      { type: 'video', video: { source: 'embed' } },
      today
    ),
    false
  );
  assert.equal(
    offline.isPlayableOffline(
      { type: 'horoscope', horoscope: { date: '2026-12-08' } },
      today
    ),
    true
  );
  assert.equal(
    offline.isPlayableOffline(
      { type: 'horoscope', horoscope: { date: '2026-12-07' } },
      today
    ),
    false
  );
  assert.equal(offline.localDate(today), '2026-12-08');
});

test('range headers', () => {
  assert.deepEqual(offline.parseRange('bytes=0-', 1000), {
    start: 0,
    end: 999,
  });
  assert.deepEqual(offline.parseRange('bytes=100-199', 1000), {
    start: 100,
    end: 199,
  });
  assert.deepEqual(offline.parseRange('bytes=900-5000', 1000), {
    start: 900,
    end: 999,
  });
  assert.deepEqual(offline.parseRange('bytes=-200', 1000), {
    start: 800,
    end: 999,
  });
  assert.equal(offline.parseRange('bytes=1000-', 1000), null);
  assert.equal(offline.parseRange('bytes=-', 1000), null);
  assert.equal(offline.parseRange('items=0-1', 1000), null);
});

test('player paths', () => {
  assert.equal(offline.isPlayerPath('/signage/lobby'), true);
  assert.equal(offline.isPlayerPath('/signage/lobby/'), true);
  assert.equal(offline.isPlayerPath('/signage'), false);
  assert.equal(offline.isPlayerPath('/signage/sw.js'), false);
  assert.equal(
    offline.isPlayerPath('/signage/assets/css/signage-player.css'),
    false
  );
  assert.equal(
    offline.isPlayerPath('/panel/pages/signage+screens+lobby'),
    false
  );
});

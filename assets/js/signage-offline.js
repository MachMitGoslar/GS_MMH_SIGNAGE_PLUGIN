/**
 * Signage player – offline helpers.
 *
 * Pure functions shared by the player page (templates/screen.php), the
 * service worker (signage-sw.js) and the node tests (tests/js). No DOM, no
 * network: everything here can be tested with a fixed clock.
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  } else {
    root.SignageOffline = api;
  }
})(typeof self !== 'undefined' ? self : this, function () {
  const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

  const MB = 1024 * 1024;

  const limits = {
    // larger files are streamed and skipped while offline
    maxFileBytes: 200 * MB,
    // all cached media of a player together
    maxTotalBytes: 1024 * MB,
  };

  /**
   * Wait time before the next try after `failures` failed contacts:
   * 5 s, 10 s, 20 s … up to 5 min, ±20 % jitter so that several players
   * do not hit a recovering server at the same moment.
   */
  function backoffDelay(failures, options = {}) {
    const base = options.base ?? 5000;
    const max = options.max ?? 300000;
    const random = options.random ?? Math.random;

    if (failures <= 0) {
      return 0;
    }

    const delay = Math.min(max, base * 2 ** (failures - 1));

    return Math.round(Math.min(max, delay * (0.8 + random() * 0.4)));
  }

  /**
   * Same-origin files the player needs offline (media and site assets),
   * collected from the content JSON.
   */
  function collectAssetUrls(data, origin) {
    const urls = new Set();

    const visit = value => {
      if (typeof value === 'string') {
        if (!/^(https?:\/\/|\/)/.test(value)) {
          return;
        }
        let url;
        try {
          url = new URL(value, origin);
        } catch {
          return;
        }
        if (url.origin === origin && /^\/(media|assets)\//.test(url.pathname)) {
          urls.add(url.href);
        }
      } else if (Array.isArray(value)) {
        value.forEach(visit);
      } else if (value && typeof value === 'object') {
        Object.values(value).forEach(visit);
      }
    };

    visit(data);

    return [...urls];
  }

  function seconds(value) {
    const match = /^(\d{1,2}):(\d{2})(?::(\d{2}))?/.exec(
      String(value ?? '').trim()
    );

    return match
      ? Number(match[1]) * 3600 + Number(match[2]) * 60 + Number(match[3] ?? 0)
      : null;
  }

  /**
   * Is the screen inside its active hours at `date`? Same rules as
   * ChannelSchedule::isWithinActiveTimes in PHP. `null` = always active
   * (panel preview), no ranges = never active.
   */
  function isWithinActiveTimes(ranges, date) {
    if (ranges === null || ranges === undefined) {
      return true;
    }
    if (!Array.isArray(ranges)) {
      return false;
    }

    const day = DAYS[date.getDay()];
    const current =
      date.getHours() * 3600 + date.getMinutes() * 60 + date.getSeconds();

    return ranges.some(range => {
      if (!range || typeof range !== 'object') {
        return false;
      }

      const days = (Array.isArray(range.days) ? range.days : []).filter(value =>
        DAYS.includes(value)
      );
      if (days.length > 0 && !days.includes(day)) {
        return false;
      }

      let start = seconds(range.start);
      let end = seconds(range.end);
      if (start === null && end === null) {
        return false;
      }
      start ??= 0;
      end ??= 86400;

      return end <= start
        ? current >= start || current < end
        : current >= start && current < end;
    });
  }

  /**
   * Calendar events that have not ended yet (offline the last known list
   * gets older; finished events are dropped). Events without times stay.
   */
  function upcomingEvents(events, nowMs) {
    if (!Array.isArray(events)) {
      return [];
    }

    return events.filter(event => {
      const start = Number(event?.start_timestamp);
      const end = Number(event?.end_timestamp);

      if (Number.isFinite(end) && end > 0) {
        return end * 1000 > nowMs;
      }
      if (Number.isFinite(start) && start > 0) {
        return (start + (event.all_day ? 86400 : 3600)) * 1000 > nowMs;
      }

      return true;
    });
  }

  /**
   * Local date as YYYY-MM-DD.
   */
  function localDate(date) {
    const pad = value => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
  }

  /**
   * Can the slide be shown without a connection? Third-party embeds
   * (Canva, YouTube …) cannot, nor horoscopes of another day.
   */
  function isPlayableOffline(slide, date) {
    if (!slide) {
      return false;
    }
    if (slide.type === 'canva') {
      return false;
    }
    if (slide.type === 'video' && slide.video?.source !== 'upload') {
      return false;
    }
    if (
      slide.type === 'horoscope' &&
      slide.horoscope?.date &&
      slide.horoscope.date !== localDate(date)
    ) {
      return false;
    }

    return true;
  }

  /**
   * HTTP Range header ("bytes=0-", "bytes=100-199", "bytes=-500") for a body
   * of `size` bytes: inclusive start and end, or null if not satisfiable.
   */
  function parseRange(header, size) {
    const match = /^bytes=(\d*)-(\d*)$/.exec(String(header ?? '').trim());
    if (!match || (match[1] === '' && match[2] === '') || size <= 0) {
      return null;
    }

    let start;
    let end;
    if (match[1] === '') {
      const length = Number(match[2]);
      if (length === 0) {
        return null;
      }
      start = Math.max(0, size - length);
      end = size - 1;
    } else {
      start = Number(match[1]);
      end = match[2] === '' ? size - 1 : Math.min(Number(match[2]), size - 1);
    }

    return start <= end && start < size ? { start, end } : null;
  }

  /**
   * Path of a player page (/signage/<screen>), not the onboarding page,
   * the service worker or plugin assets.
   */
  function isPlayerPath(pathname) {
    return (
      /^\/signage\/[^/]+\/?$/.test(pathname) &&
      !/^\/signage\/sw\.js$/.test(pathname)
    );
  }

  return {
    limits,
    backoffDelay,
    collectAssetUrls,
    isWithinActiveTimes,
    upcomingEvents,
    localDate,
    isPlayableOffline,
    parseRange,
    isPlayerPath,
  };
});

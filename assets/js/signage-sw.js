/**
 * Signage player – service worker.
 *
 * Keeps a player running through server outages:
 * - player page and its CSS/fonts: network first, cached copy as fallback
 * - content JSON (/api/signage/content/…): network first with timeout,
 *   last good answer as fallback (marked with X-Signage-Offline: 1)
 * - media (/media/…, URLs contain a hash and never change): cache first;
 *   the player sends the list of all media of its programme, they are
 *   fetched ahead of time and removed again once no longer used
 *
 * Only requests of player pages are cached; everything else passes through.
 * Served at /signage/sw.js with "Service-Worker-Allowed: /".
 */
importScripts('/signage/assets/js/signage-offline.js');

const { limits, parseRange, isPlayerPath } = self.SignageOffline;

const VERSION = 'v2';
const SHELL_CACHE = `signage-shell-${VERSION}`;
const CONTENT_CACHE = `signage-content-${VERSION}`;
const MEDIA_CACHE = `signage-media-${VERSION}`;
const CACHES = [SHELL_CACHE, CONTENT_CACHE, MEDIA_CACHE];
// shorter than the player's content timeout, so the cached copy arrives in time
const NETWORK_TIMEOUT = 6000;

let precacheRun = 0;

self.addEventListener('install', () => {
  self.skipWaiting();
});

self.addEventListener('activate', event => {
  event.waitUntil(
    (async () => {
      const names = await caches.keys();
      await Promise.all(
        names
          .filter(name => name.startsWith('signage-') && !CACHES.includes(name))
          .map(name => caches.delete(name))
      );
      await self.clients.claim();
    })()
  );
});

/**
 * fetch() that gives up after NETWORK_TIMEOUT; server errors (5xx) count as
 * failure too, so a proxy error page never replaces the cached copy.
 *
 * The request is passed on unchanged (no init object): Safari refuses to
 * copy a navigation request with options, which made every page load fail.
 */
async function fetchWithTimeout(request) {
  let timer;
  const timeout = new Promise((resolve, reject) => {
    timer = setTimeout(() => reject(new Error('timeout')), NETWORK_TIMEOUT);
  });

  try {
    const response = await Promise.race([fetch(request), timeout]);
    if (response.status >= 500) {
      throw new Error(`HTTP ${response.status}`);
    }

    return response;
  } finally {
    clearTimeout(timer);
  }
}

/**
 * Safari does not accept a redirected response as answer to a navigation:
 * hand out a fresh copy without the redirect flag.
 */
async function withoutRedirect(response) {
  if (!response.redirected) {
    return response;
  }

  return new Response(await response.blob(), {
    status: response.status,
    statusText: response.statusText,
    headers: response.headers,
  });
}

/**
 * Shown instead of the browser's error page when the player page was never
 * stored: it tries again by itself, so a kiosk never gets stuck.
 */
function offlinePage() {
  const html = `<!DOCTYPE html>
<html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Keine Verbindung</title>
<style>html,body{height:100%;margin:0;background:#000;color:#ccc;font:2vmin/1.4 system-ui,sans-serif;display:grid;place-items:center;text-align:center}</style>
</head><body><div><p>Keine Verbindung zum Server.</p><p>Neuer Versuch in wenigen Sekunden …</p></div>
<script>

const retry = () => location.reload();
setTimeout(retry, 15000);
addEventListener('online', retry);
</script></body></html>`;

  return new Response(html, {
    status: 503,
    headers: {
      'Content-Type': 'text/html; charset=UTF-8',
      'Cache-Control': 'no-store',
    },
  });
}

function cacheKey(url) {
  const key = new URL(url);
  key.hash = '';

  return key.href;
}

async function isFromPlayer(event) {
  if (event.request.mode === 'navigate') {
    return isPlayerPath(new URL(event.request.url).pathname);
  }

  const client = event.clientId ? await self.clients.get(event.clientId) : null;

  return client ? isPlayerPath(new URL(client.url).pathname) : false;
}

function markOffline(response) {
  const headers = new Headers(response.headers);
  headers.set('X-Signage-Offline', '1');

  return response
    .blob()
    .then(body => new Response(body, { status: response.status, headers }));
}

async function networkFirst(event, cacheName, markFallback) {
  const cache = await caches.open(cacheName);
  const key = cacheKey(event.request.url);
  const isPage = event.request.mode === 'navigate';

  try {
    const response = await fetchWithTimeout(event.request);
    if (response.status === 200) {
      await cache.put(key, response.clone());
    }

    return isPage ? withoutRedirect(response) : response;
  } catch (error) {
    const cached = await cache.match(key);
    if (cached) {
      return markFallback ? markOffline(cached) : withoutRedirect(cached);
    }
    if (isPage) {
      return offlinePage();
    }

    throw error;
  }
}

/**
 * Cached media; Range requests of <video> are answered with 206.
 */
async function rangeAware(request, cached) {
  const range = request.headers.get('Range');
  if (!range) {
    return cached;
  }

  const blob = await cached.blob();
  const part = parseRange(range, blob.size);
  if (!part) {
    return new Response(null, {
      status: 416,
      headers: { 'Content-Range': `bytes */${blob.size}` },
    });
  }

  const headers = new Headers(cached.headers);
  headers.set('Content-Range', `bytes ${part.start}-${part.end}/${blob.size}`);
  headers.set('Content-Length', String(part.end - part.start + 1));

  return new Response(blob.slice(part.start, part.end + 1), {
    status: 206,
    headers,
  });
}

async function media(event) {
  const cache = await caches.open(MEDIA_CACHE);
  const cached = await cache.match(cacheKey(event.request.url));

  return cached ? rangeAware(event.request, cached) : fetch(event.request);
}

/**
 * Page assets (CSS, fonts, logo, scripts) do not carry a hash: network
 * first, cached copy only as fallback.
 */
async function asset(event) {
  const cache = await caches.open(SHELL_CACHE);
  const key = cacheKey(event.request.url);

  try {
    const response = await fetchWithTimeout(event.request);
    if (response.status === 200 && !event.request.headers.get('Range')) {
      await cache.put(key, response.clone());
    }

    return response;
  } catch (error) {
    const cached =
      (await cache.match(key)) ??
      (await caches.open(MEDIA_CACHE).then(media => media.match(key)));
    if (cached) {
      return rangeAware(event.request, cached);
    }

    throw error;
  }
}

self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);
  if (url.origin !== self.location.origin || url.searchParams.has('preview')) {
    return;
  }

  let handler = null;
  if (request.mode === 'navigate') {
    if (isPlayerPath(url.pathname)) {
      handler = () => networkFirst(event, SHELL_CACHE, false);
    }
  } else if (url.pathname.startsWith('/api/signage/content/')) {
    handler = () => networkFirst(event, CONTENT_CACHE, true);
  } else if (url.pathname.startsWith('/media/')) {
    handler = () => media(event);
  } else if (/^\/(assets|signage\/assets)\//.test(url.pathname)) {
    handler = () => asset(event);
  }

  if (!handler) {
    return;
  }

  event.respondWith(
    (async () => {
      if (!(await isFromPlayer(event))) {
        return fetch(request);
      }

      return handler();
    })()
  );
});

/**
 * Stores the player page and its content JSON right away. The first visit
 * is not controlled by the service worker yet, so without this a restart
 * without connection after a single visit had nothing to show.
 */
async function storeShell(page, content) {
  const entries = [
    [SHELL_CACHE, page],
    [CONTENT_CACHE, content],
  ].filter(([, url]) => typeof url === 'string' && url !== '');

  for (const [cacheName, url] of entries) {
    const key = cacheKey(url);
    if (new URL(key).origin !== self.location.origin) {
      continue;
    }

    try {
      const response = await fetchWithTimeout(
        new Request(key, { credentials: 'same-origin' })
      );
      if (response.status === 200 && !response.redirected) {
        await (await caches.open(cacheName)).put(key, response);
      }
    } catch (error) {
      console.warn('[signage-sw] not stored:', key, error?.message);
    }
  }
}

/**
 * Fetches every file of the programme into the media cache (one after
 * another, to spare the server) and removes media no longer used.
 */
async function precache(urls) {
  const run = ++precacheRun;
  const cache = await caches.open(MEDIA_CACHE);
  const wanted = new Set(urls.map(cacheKey));

  let total = 0;
  for (const request of await cache.keys()) {
    if (!wanted.has(request.url)) {
      await cache.delete(request);
      continue;
    }
    const cached = await cache.match(request);
    total += Number(cached?.headers.get('Content-Length') ?? 0);
  }

  for (const url of wanted) {
    if (run !== precacheRun) {
      return;
    }
    if (await cache.match(url)) {
      continue;
    }

    try {
      const response = await fetch(url, { cache: 'no-cache' });
      if (response.status !== 200) {
        continue;
      }

      const size = Number(response.headers.get('Content-Length') ?? 0);
      if (size > limits.maxFileBytes || total + size > limits.maxTotalBytes) {
        console.warn('[signage-sw] not cached (too large):', url, size);
        continue;
      }

      await cache.put(url, response);
      total += size;
    } catch (error) {
      // offline again – the next content load tries again
      console.warn('[signage-sw] precache failed:', url, error?.message);

      return;
    }
  }
}

self.addEventListener('message', event => {
  const data = event.data ?? {};

  if (data.type === 'precache' && Array.isArray(data.urls)) {
    event.waitUntil(
      storeShell(data.page, data.content).then(() => precache(data.urls))
    );
  }
});

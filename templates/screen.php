<?php
/**
 * Screen Template
 *
 * Frontend display template for digital signage screens.
 * Handles access control, content loading, and player initialization.
 */

// Panel preview: logged-in users may render the player without device approval
// and optionally force a channel/slide (?preview=1&channel=…&slide=…&orientation=…).
$isPreview = kirby()->user() !== null && get('preview') === '1';
$previewQuery = '';
$orientation = (string) $page->orientation();
if ($isPreview) {
    $previewQuery = '?' . http_build_query(array_filter([
        'preview' => '1',
        'channel' => get('channel'),
        'slide' => get('slide'),
    ]));
    if (in_array(get('orientation'), ['vertical', 'horizontal'], true)) {
        $orientation = get('orientation');
    }
}
?>
<!DOCTYPE html>
<html lang="de" data-orientation="<?= $orientation ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $page->title() ?> - Digital Signage</title>

    <!-- Design System CSS -->
    <link rel="stylesheet" href="<?= url('/assets/css/design-system/tokens/colors.css') ?>">
    <link rel="stylesheet" href="<?= url('/assets/css/design-system/tokens/fonts.css') ?>">
    <link rel="stylesheet" href="<?= url('/assets/css/design-system/layout/grid.css') ?>">

    <!-- Signage Player Styles -->
    <link rel="stylesheet" href="<?= url('signage/assets/css/signage-player.css') ?>">
</head>
<body data-orientation="<?= $orientation ?>">

    <div id="signage-player"></div>
    <div class="loading" id="loading-indicator"></div>
    <div id="offline-indicator" aria-hidden="true"></div>

    <script src="<?= url('signage/assets/js/signage-offline.js') ?>"></script>
    <script>
        /**
         * Signage Player
         * Client-side content rotation and access control
         */

        const SignagePlayer = {
            config: {
                screenSlug: '<?= $page->slug() ?>',
                apiBase: '<?= url('api/signage') ?>',
                onboardingUrl: '<?= url('signage') ?>',
                standbyLogoUrl: '<?= url('/assets/svg/machmit-logo.svg') ?>',
                serviceWorkerUrl: '<?= url('signage/sw.js') ?>',
                requiresAccessControl: <?= !$isPreview && $page->whitelist_enabled()->toBool() ? 'true' : 'false' ?>,
                isPreview: <?= $isPreview ? 'true' : 'false' ?>,
                previewQuery: <?= json_encode($previewQuery) ?>,
                // ask for changes (and access) every 15 s; after failures the
                // wait grows step by step up to 5 min (SignageOffline.backoffDelay)
                syncInterval: 15000,
                requestTimeout: 8000,
                // longer than the service worker's network timeout (6 s): it
                // answers with the cached programme before the player gives up
                contentTimeout: 12000,
                // two failed contacts in a row = offline (embeds are skipped …)
                offlineAfterFailures: 2,
                // the offline dot appears after this long without a connection
                indicatorAfter: 120000,
                // offline: re-check active hours, past events, horoscope date
                tickInterval: 30000,
                // re-send the media list to the service worker (finish downloads)
                precacheInterval: 600000,
            },

            state: {
                uuid: null,
                accessStatus: null,
                contentData: null,
                contentRevision: null,
                contentFromCache: false,
                renderKey: null,
                currentSlideIndex: 0,
                activeAnimation: null,
                treeCursor: {},
                treeLastPoints: {},
                horoscopeCursor: {},
                slideTimeout: null,
                syncTimeoutId: null,
                syncing: false,
                failures: 0,
                offline: false,
                offlineSince: null,
                lastPrecache: 0,
                redirectTimeoutId: null,
            },

            /**
             * Initialize player
             */
            async init() {
                this.registerServiceWorker();

                if (!this.config.isPreview) {
                    // device id: access control and the "last seen" list in the panel
                    this.state.uuid = this.getOrCreateUUID();
                }

                window.addEventListener('online', () => this.syncNow());
                setInterval(() => this.tick(), this.config.tickInterval);

                this.showLoading(true);
                await this.heartbeat();
                this.showLoading(false);
            },

            /**
             * The service worker keeps page, content and media for offline use.
             * Not in the panel preview.
             */
            registerServiceWorker() {
                if (this.config.isPreview || !('serviceWorker' in navigator) || !window.isSecureContext) {
                    return;
                }

                navigator.serviceWorker
                    .register(this.config.serviceWorkerUrl, { scope: '/' })
                    .catch((error) => console.warn('⚠️ Service worker not registered:', error));
                navigator.storage?.persist?.().catch(() => {});
            },

            /**
             * Get or create device UUID
             */
            getOrCreateUUID() {
                let uuid = localStorage.getItem('signage_onboarding_uuid');
                if (!uuid) {
                    uuid = localStorage.getItem('signage_device_uuid');
                }

                if (!uuid) {
                    uuid = this.generateUUID();
                }

                localStorage.setItem('signage_onboarding_uuid', uuid);
                localStorage.setItem('signage_device_uuid', uuid);

                return uuid;
            },

            /**
             * Generate UUID v4
             */
            generateUUID() {
                return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
                    const r = Math.random() * 16 | 0;
                    const v = c == 'x' ? r : (r & 0x3 | 0x8);
                    return v.toString(16);
                });
            },

            /**
             * fetch() with timeout. Network errors, timeouts and HTTP errors
             * throw – the caller keeps the last good state.
             */
            async request(url, options = {}, timeout = this.config.requestTimeout) {
                const controller = new AbortController();
                const timer = setTimeout(() => controller.abort(), timeout);

                try {
                    const response = await fetch(url, { ...options, signal: controller.signal, cache: 'no-store' });
                    if (!response.ok && response.status !== 304) {
                        throw new Error(`HTTP ${response.status}`);
                    }

                    return response;
                } finally {
                    clearTimeout(timer);
                }
            },

            async requestJson(url, options = {}) {
                const response = await this.request(url, options);

                return response.json();
            },

            /**
             * One contact with the server: access (if required) and the content
             * revision; loads the content only if it changed. Failures never
             * replace what the screen shows.
             */
            async heartbeat() {
                if (this.state.syncing) {
                    return;
                }

                this.state.syncing = true;
                const offlineSeconds = this.state.offlineSince
                    ? Math.round((Date.now() - this.state.offlineSince) / 1000)
                    : 0;

                try {
                    let revision;

                    if (this.config.requiresAccessControl) {
                        const data = await this.requestJson(this.config.apiBase + '/check-access', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                screen: this.config.screenSlug,
                                uuid: this.state.uuid,
                                offline_seconds: offlineSeconds || undefined,
                            }),
                        });

                        if (!['granted', 'pending', 'denied'].includes(data?.access)) {
                            throw new Error('Unexpected access answer');
                        }

                        this.state.accessStatus = data.access;

                        if (data.access !== 'granted') {
                            this.markOnline();
                            data.access === 'pending' ? this.showAccessPending() : this.showAccessDenied(data.message);
                            return;
                        }
                        if (data.message && data.message !== 'Device approved') {
                            this.markOnline();
                            this.redirectToOnboarding(300);
                            return;
                        }

                        revision = data.revision ?? null;
                    } else {
                        const query = this.config.isPreview
                            ? this.config.previewQuery
                            : '?' + new URLSearchParams({
                                device: this.state.uuid || '',
                                ...(offlineSeconds ? { offline: String(offlineSeconds) } : {}),
                            });
                        const data = await this.requestJson(`${this.config.apiBase}/content-state/${this.config.screenSlug}${query}`);
                        if (!data?.revision) {
                            throw new Error('Unexpected content state');
                        }

                        revision = data.revision;
                    }

                    if (!this.state.contentData || this.state.contentFromCache || !revision || revision !== this.state.contentRevision) {
                        await this.loadContent();
                    }

                    this.markOnline();
                } catch (error) {
                    this.markFailure(error);

                    // first start without a connection: the service worker may
                    // still have the last programme
                    if (!this.state.contentData) {
                        await this.loadContent().catch(() => {});
                        if (!this.state.contentData) {
                            this.showWaiting();
                        }
                    }
                } finally {
                    this.state.syncing = false;
                    this.scheduleHeartbeat();
                }
            },

            scheduleHeartbeat() {
                clearTimeout(this.state.syncTimeoutId);

                const delay = this.state.failures > 0
                    ? SignageOffline.backoffDelay(this.state.failures)
                    : this.config.syncInterval;

                this.state.syncTimeoutId = setTimeout(() => this.heartbeat(), delay);
            },

            syncNow() {
                clearTimeout(this.state.syncTimeoutId);
                this.heartbeat();
            },

            /**
             * Load content data. Unchanged content is answered with 304. If the
             * service worker answers from its cache, the copy is shown only
             * when nothing better is there, and the call counts as failed.
             */
            async loadContent() {
                const headers = {};
                if (this.state.contentData && !this.state.contentFromCache && this.state.contentRevision) {
                    headers['If-None-Match'] = `"${this.state.contentRevision}"`;
                }

                const response = await this.request(
                    `${this.config.apiBase}/content/${this.config.screenSlug}${this.config.previewQuery}`,
                    { headers },
                    this.config.contentTimeout,
                );

                if (response.status === 304) {
                    return;
                }

                const data = await response.json();
                const fromCache = response.headers.get('X-Signage-Offline') === '1';

                if (fromCache && this.state.contentData && !this.state.contentFromCache) {
                    throw new Error('Server not reachable (cached copy)');
                }

                this.state.contentData = data;
                this.state.contentRevision = data.revision || null;
                this.state.contentFromCache = fromCache;

                if (fromCache) {
                    this.state.offline = true;
                    this.state.offlineSince ??= Date.now();
                }

                this.updateDisplay(true);

                if (fromCache) {
                    throw new Error('Server not reachable (cached copy)');
                }

                this.precache(true);
            },

            markOnline() {
                if (this.state.offlineSince) {
                    const seconds = Math.round((Date.now() - this.state.offlineSince) / 1000);
                    console.info(`✅ Connection back after ${seconds} s`);
                }

                const wasOffline = this.state.offline;
                this.state.failures = 0;
                this.state.offline = false;
                this.state.offlineSince = null;
                this.updateIndicator();

                if (wasOffline) {
                    this.updateDisplay();
                }
            },

            markFailure(error) {
                this.state.failures++;
                this.state.offlineSince ??= Date.now();

                if (this.state.failures === 1 || this.state.failures % 10 === 0) {
                    console.warn(`⚠️ Server not reachable (${this.state.failures}×):`, error?.message || error);
                }

                if (!this.state.offline && this.state.failures >= this.config.offlineAfterFailures) {
                    this.state.offline = true;
                    this.updateDisplay();
                }

                this.updateIndicator();
            },

            /**
             * Every 30 s: offline the player decides itself about standby
             * (active hours) and drops what is outdated.
             */
            tick() {
                this.updateIndicator();
                this.updateDisplay();

                if (!this.state.offline && Date.now() - this.state.lastPrecache > this.config.precacheInterval) {
                    this.precache();
                }
            },

            updateIndicator() {
                const indicator = document.getElementById('offline-indicator');
                const since = this.state.offlineSince;
                const visible = !this.config.isPreview && since !== null && Date.now() - since >= this.config.indicatorAfter;

                indicator.classList.toggle('visible', visible);
                indicator.title = visible
                    ? `Keine Verbindung seit ${new Date(since).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })}`
                    : '';
            },

            /**
             * Programme or standby. Online the server decides; offline the
             * active hours sent with the content.
             */
            displayMode(data) {
                if (data.status !== 'active' && data.status !== 'standby') {
                    return 'message';
                }
                if (this.state.offline && data.screen && 'active_times' in data.screen) {
                    return SignageOffline.isWithinActiveTimes(data.screen.active_times, new Date()) ? 'active' : 'standby';
                }

                return data.status;
            },

            /**
             * Slides to play. Offline: no third-party embeds, no horoscopes of
             * another day, only events that have not ended.
             */
            playableSlides(data) {
                const slides = Array.isArray(data.slides) ? data.slides : [];

                if (!this.state.offline) {
                    return slides;
                }

                const now = new Date();

                return slides
                    .filter((slide) => SignageOffline.isPlayableOffline(slide, now))
                    .map((slide) => slide.type === 'calendar' && slide.calendar
                        ? { ...slide, calendar: { ...slide.calendar, events: SignageOffline.upcomingEvents(slide.calendar.events, now.getTime()) } }
                        : slide);
            },

            /**
             * Shows the current content – rebuilt only when something that
             * matters changed (revision, mode, online/offline, offline every 30 min).
             */
            updateDisplay(force = false) {
                const data = this.state.contentData;
                if (!data) {
                    return;
                }

                const mode = this.displayMode(data);
                const now = new Date();
                const key = [
                    data.revision,
                    mode,
                    this.state.offline ? `offline|${SignageOffline.localDate(now)}|${Math.floor(now.getTime() / 1800000)}` : 'online',
                ].join('|');

                if (!force && key === this.state.renderKey) {
                    return;
                }
                this.state.renderKey = key;

                if (mode === 'message') {
                    this.stopRotation();
                    this.showError(data.message || 'No content available');
                    return;
                }

                const slides = mode === 'active' ? this.playableSlides(data) : [];
                if (slides.length === 0 || !data.channel) {
                    this.stopRotation();
                    this.showStandby(data);
                    return;
                }

                this.renderSlides(slides);
                this.startRotation();
            },

            stopRotation() {
                clearTimeout(this.state.slideTimeout);
                this.state.slideTimeout = null;
                if (this.state.activeAnimation) {
                    this.state.activeAnimation.cancel();
                    this.state.activeAnimation = null;
                }
            },

            /**
             * Hands every file of the programme (images, videos, CSS, fonts) to
             * the service worker, which downloads them ahead of time.
             */
            precache(force = false) {
                if (this.config.isPreview || !this.state.contentData || !('serviceWorker' in navigator)) {
                    return;
                }
                if (!force && Date.now() - this.state.lastPrecache < this.config.precacheInterval) {
                    return;
                }
                this.state.lastPrecache = Date.now();

                const origin = window.location.origin;
                const urls = new Set(SignageOffline.collectAssetUrls(this.state.contentData, origin));
                urls.add(new URL(this.config.standbyLogoUrl, origin).href);
                performance.getEntriesByType('resource').forEach((entry) => {
                    const url = new URL(entry.name);
                    if (url.origin === origin && /^\/(assets|signage\/assets)\//.test(url.pathname)) {
                        urls.add(url.href);
                    }
                });

                navigator.serviceWorker.ready
                    .then((registration) => registration.active?.postMessage({
                        type: 'precache',
                        urls: [...urls],
                        // page and content are stored as well: the very first
                        // visit is not controlled by the service worker yet
                        page: window.location.href.split('#')[0],
                        content: new URL(`${this.config.apiBase}/content/${this.config.screenSlug}`, origin).href,
                    }))
                    .catch(() => {});
            },

            redirectToOnboarding(delay = 1200) {
                if (this.state.redirectTimeoutId) {
                    return;
                }

                this.state.redirectTimeoutId = window.setTimeout(() => {
                    window.location.href = this.config.onboardingUrl;
                }, delay);
            },

            /**
             * Render slides
             */
            renderSlides(slides) {
                const player = document.getElementById('signage-player');
                player.innerHTML = '';
                player.style.backgroundColor = this.state.contentData.channel.background.background_color || '#000000';
                slides.forEach((slide, index) => {
                    const slideEl = document.createElement('div');
                    const effectiveBackground = this.getEffectiveBackground(slide);
                    slideEl.className = 'signage-slide';
                    slideEl.dataset.transition = slide.transition || 'fade';
                    slideEl.dataset.duration = slide.duration;
                    slideEl.dataset.slideId = slide.id || String(index);
                    slideEl.style.transitionDuration = `${slide.transition_duration || 1}s`;

                    // Apply background
                    this.applyBackground(slideEl, effectiveBackground);
                    this.applyTextTheme(slideEl, slide.scheme || effectiveBackground?.scheme || 'dark');

                    // Render content
                    const contentWrapper = document.createElement('div');
                    contentWrapper.className = slide.type === 'template' || slide.type === 'horoscope'
                        ? 'slide-content slide-content--template'
                        : slide.type === 'christmas_tree'
                            ? 'slide-content slide-content--tree'
                            : 'slide-content';
                    contentWrapper.innerHTML = this.renderSlideContent(slide);
                    if (slide.type === 'horoscope') {
                        slideEl.horoscopeData = slide.horoscope || null;
                    }
                    if (slide.type === 'christmas_tree') {
                        slideEl.treeData = slide.christmas_tree || null;
                        // a photo/video background (e.g. the MMH interior) shows through a tinted glass layer
                        contentWrapper.querySelector('.tree-slide')?.classList.toggle(
                            'tree-slide--photo',
                            ['image', 'video'].includes(effectiveBackground?.type)
                        );
                    }
                    
                    slideEl.appendChild(contentWrapper);
                    player.appendChild(slideEl);
                });

                this.fitSlides();
            },

            /**
             * Choose the text size (--fit) of every slide so that its content
             * fits the screen: too much text or too long words shrink, only the
             * list template also grows if there are few cards. 1 is the size
             * from the stylesheet.
             */
            fitSlides() {
                const minFit = 0.3;
                // below this size long words may break instead of shrinking further
                const minFitForWords = 0.7;

                document.querySelectorAll('.signage-slide').forEach((slide) => {
                    const box = slide.querySelector('.template-slide, .calendar-grid, .tree-slide');

                    if (!box) {
                        return;
                    }

                    const styles = window.getComputedStyle(slide);
                    const inner = slide.clientHeight
                        - parseFloat(styles.paddingTop)
                        - parseFloat(styles.paddingBottom);
                    // .slide-content of a calendar is limited to 90 %
                    const available = box.matches('.calendar-grid') ? inner * 0.9 : inner;

                    if (available <= 0) {
                        return;
                    }

                    const isTree = box.matches('.tree-slide');
                    const words = Array.from(box.querySelectorAll(
                        '.template-slide__title, .template-slide__highlight, .template-slide__caption,'
                        + ' .template-slide__card-title, .template-slide__date-item dd,'
                        + ' .agenda-card-title, .tree-slide__title, .horoscope-card__name'
                    ));
                    words.forEach((element) => {
                        element.dataset.fitWords = '';
                    });

                    const hasTooLongWords = () => {
                        slide.classList.add('is-measuring');
                        const found = words.some((element) => element.scrollWidth > element.clientWidth + 1);
                        slide.classList.remove('is-measuring');
                        return found;
                    };

                    const fits = (fit) => {
                        slide.style.setProperty('--fit', fit.toFixed(3));
                        return (isTree || box.offsetHeight <= available + 1)
                            && (fit <= minFitForWords || !hasTooLongWords());
                    };

                    let low = minFit;
                    let high = box.matches('.template-slide--list') ? 1.4 : 1;

                    if (fits(high)) {
                        return;
                    }

                    for (let step = 0; step < 8; step++) {
                        const middle = (low + high) / 2;

                        if (fits(middle)) {
                            low = middle;
                        } else {
                            high = middle;
                        }
                    }

                    // a little less, so that rounding never breaks a word or line
                    fits(low * 0.99);
                });
            },

            getEffectiveBackground(slide) {
                const slideBackground = slide?.background || null;

                if (slideBackground && slideBackground.type && slideBackground.type !== 'none') {
                    return slideBackground;
                }

                if (slide?.type === 'christmas_tree') {
                    return { type: 'color', color: '#0b1430', overlay: { enabled: false } };
                }

                // Slides from a combined ("add") channel bring that channel's
                // default background along.
                return slide?.channel_background
                    || this.state.contentData?.channel?.background
                    || slideBackground;
            },

            /**
             * Text colours for blocks, calendar etc. The colour scheme comes
             * from the slide (or its channel): "light" = dark text on a light
             * look, "dark" = light text. Templates use the same scheme as
             * their CSS modifier (template-slide--light/--dark).
             */
            applyTextTheme(slideEl, scheme) {
                const theme = this.getTextTheme(scheme);
                slideEl.dataset.scheme = scheme === 'light' ? 'light' : 'dark';
                slideEl.style.setProperty('--signage-text-color', theme.text);
                slideEl.style.setProperty('--signage-muted-color', theme.muted);
                slideEl.style.setProperty('--signage-surface-color', theme.surface);
                slideEl.style.setProperty('--signage-surface-strong-color', theme.surfaceStrong);
                slideEl.style.setProperty('--signage-border-color', theme.border);
                slideEl.style.setProperty('--signage-shadow-color', theme.shadow);
                slideEl.style.setProperty('--signage-accent-surface-color', theme.accentSurface);
            },

            getTextTheme(scheme) {
                if (scheme === 'light') {
                    return {
                        text: '#000000',
                        muted: '#4e4e4d',
                        surface: '#ffffff',
                        surfaceStrong: '#ffffff',
                        border: 'rgb(0 0 0 / 10%)',
                        shadow: 'rgb(0 0 0 / 10%)',
                        accentSurface: 'rgba(252, 206, 76, 0.18)',
                    };
                }

                return {
                    text: '#ffffff',
                    muted: '#d9d9d9',
                    surface: 'rgba(255, 255, 255, 0.08)',
                    surfaceStrong: 'rgba(255, 255, 255, 0.12)',
                    border: 'rgba(255, 255, 255, 0.12)',
                    shadow: 'rgba(0, 0, 0, 0.18)',
                    accentSurface: 'rgba(252, 206, 76, 0.12)',
                };
            },

            normalizeHexColor(color) {
                if (typeof color !== 'string' || !color.startsWith('#')) {
                    return null;
                }

                let hex = color.slice(1);
                if (hex.length === 3 || hex.length === 4) {
                    hex = hex.split('').slice(0, 3).map((char) => char + char).join('');
                } else if (hex.length >= 6) {
                    hex = hex.slice(0, 6);
                }

                return /^[0-9a-fA-F]{6}$/.test(hex) ? `#${hex}` : null;
            },

            /**
             * Apply background to slide element
             */
            applyBackground(slideEl, background) {
                if (!background || background.type === 'none') {
                    return;
                }

                if (background.type === 'image' && background.image) {
                    slideEl.style.backgroundImage = `url('${background.image.url}')`;
                    slideEl.style.backgroundPosition = background.image.position || '50% 50%';
                    slideEl.style.backgroundSize = background.image.size || 'cover';
                    slideEl.style.backgroundRepeat = 'no-repeat';
                } else if (background.type === 'video' && background.video) {
                    // Create background video element
                    const videoEl = document.createElement('video');
                    videoEl.className = 'bg-video';
                    videoEl.autoplay = true;
                    videoEl.muted = true;
                    videoEl.loop = true;
                    videoEl.playsInline = true;
                    
                    const source = document.createElement('source');
                    source.src = background.video.url;
                    source.type = background.video.type;
                    videoEl.appendChild(source);
                    
                    slideEl.appendChild(videoEl);
                } else if (background.type === 'color' && background.color) {
                    slideEl.style.backgroundColor = background.color;
                }

                // Apply overlay
                if (background.overlay && background.overlay.enabled) {
                    const overlay = document.createElement('div');
                    overlay.className = 'slide-overlay';
                    overlay.style.background = this.buildOverlayBackground(background.overlay);
                    slideEl.appendChild(overlay);
                }
            },

            /**
             * CSS background for a slide overlay.
             *
             * Linear directions follow the panel labels: "to-top" („Nach oben
             * verblassen") keeps the full color at the bottom and fades out
             * towards the top. `strength` (10–100) is how far the color reaches
             * into the image before it is fully transparent.
             */
            buildOverlayBackground(overlay) {
                const opacity = Math.max(0, Math.min(1, Number(overlay.opacity || 0) / 100));
                const color = this.normalizeHexColor(overlay.color) || '#000000';
                const gradient = overlay.gradient || 'none';
                const rawStrength = Number(overlay.strength);
                const strength = Number.isFinite(rawStrength) && rawStrength > 0
                    ? Math.max(10, Math.min(100, rawStrength))
                    : 100;

                const full = this.hexToRgba(color, opacity);
                const half = this.hexToRgba(color, opacity * 0.5);
                const clear = this.hexToRgba(color, 0);

                if (gradient === 'radial') {
                    // Transparent centre, the edge reaches `strength` % inwards.
                    const inner = 100 - strength;
                    const middle = 100 - strength / 2;

                    return `radial-gradient(ellipse farthest-corner at center, ${clear} ${inner}%, ${half} ${middle}%, ${full} 100%)`;
                }

                const directions = {
                    'to-top': 'to top',
                    'to-bottom': 'to bottom',
                    'to-left': 'to left',
                    'to-right': 'to right',
                };

                if (directions[gradient]) {
                    return `linear-gradient(${directions[gradient]}, ${full} 0%, ${half} ${strength / 2}%, ${clear} ${strength}%)`;
                }

                return full;
            },

            /**
             * Convert hex color to rgba with opacity
             */
            hexToRgba(hex, alpha) {
                const r = parseInt(hex.slice(1, 3), 16);
                const g = parseInt(hex.slice(3, 5), 16);
                const b = parseInt(hex.slice(5, 7), 16);
                return `rgba(${r}, ${g}, ${b}, ${alpha})`;
            },

            /**
             * Render individual slide content
             */
            renderSlideContent(slide) {
              switch (slide.type) {
                case 'template':
                  return this.renderTemplateSlide(slide.template, slide.scheme);
                case 'video':
                  return this.renderVideoSlide(slide.video);
                case 'calendar':
                  return this.renderCalendarSlide(slide.calendar);
                case 'canva':
                  return this.renderCanvaSlide(slide.canva);
                case 'christmas_tree':
                  return this.renderChristmasTreeSlide(slide.christmas_tree);
                case 'horoscope':
                  return this.renderHoroscopeSlide(slide.horoscope, slide.scheme);
                case 'blocks':
                  // removed slide type: until the content migration has made
                  // it a "Bild" template only its background is shown
                  return '';
                default:
                  return '<p>Unknown slide type</p>';
              }
            },

            /**
             * Render predefined template slide
             */
            renderTemplateSlide(template, scheme) {
                const preset = template?.preset || 'event_focus';
                const theme = scheme === 'light' ? 'light' : 'dark';
                const title = this.escapeHtml(template?.title || '');
                const subtitle = this.escapeHtml(template?.subtitle || '');
                const label = this.escapeHtml(template?.label || '');
                const message = this.escapeHtml(template?.message || '');
                const highlight = this.escapeHtml(template?.highlight || '');
                const footer = this.escapeHtml(template?.footer || '');
                const date = this.formatTemplateDate(template?.date || '');
                const shortDate = this.formatTemplateDateShort(template?.date || '');
                const time = this.escapeHtml(template?.time || '');
                const timeLabel = this.formatTemplateTimeRange(template?.time || '', template?.end_time || '');
                const location = this.escapeHtml(template?.location || '');
                const recurrence = this.escapeHtml(template?.recurrence || '');

                if (preset === 'kpi' || preset === 'meter') {
                    const head = (label || title || message) ? `
                        <header class="template-slide__list-head">
                            ${label ? `<p class="template-slide__label">${label}</p>` : ''}
                            ${title ? `<h1 class="template-slide__title">${title}</h1>` : ''}
                            ${message ? `<p class="template-slide__message">${message}</p>` : ''}
                        </header>
                    ` : '';
                    const body = preset === 'kpi'
                        ? this.renderKpis(template?.kpis || [])
                        : this.renderMeters(template?.meters || [], template?.meter_style || 'bars');

                    return `
                        <article class="template-slide template-slide--figures template-slide--${preset} template-slide--${theme}">
                            <div class="template-slide__list">
                                ${head}
                                ${body}
                                ${footer ? `<p class="template-slide__footer">${footer}</p>` : ''}
                            </div>
                        </article>
                    `;
                }

                // "Bild": the picture is the slide background, at most a caption
                if (preset === 'image') {
                    return title ? `
                        <article class="template-slide template-slide--image template-slide--${theme}">
                            <p class="template-slide__caption">${title}</p>
                        </article>
                    ` : '';
                }

                // "Veranstaltung" is also the layout for unknown/empty presets
                if (!['announcement', 'compact_info', 'list', 'kpi', 'meter'].includes(preset)) {
                    const eventDate = shortDate || date;
                    const eventTime = timeLabel || time;
                    const whenLabel = recurrence ? 'Wann' : 'Datum';
                    const whenValue = recurrence
                        ? `${recurrence}${eventDate ? `<small class="template-slide__date-note">ab ${eventDate}</small>` : ''}`
                        : eventDate;

                    return `
                        <article class="template-slide template-slide--event_focus template-slide--${theme}">
                            <div class="template-slide__body">
                                ${title ? `<h1 class="template-slide__title">${title}</h1>` : ''}
                                ${subtitle ? `<p class="template-slide__subtitle">${subtitle}</p>` : ''}
                            </div>
                            ${whenValue || eventTime || location ? `
                                <dl class="template-slide__date-card">
                                    ${whenValue ? `
                                        <div class="template-slide__date-item">
                                            <dt>${whenLabel}</dt>
                                            <dd>${whenValue}</dd>
                                        </div>
                                    ` : ''}
                                    ${eventTime ? `
                                        <div class="template-slide__date-item">
                                            <dt>Zeit</dt>
                                            <dd>${eventTime}</dd>
                                        </div>
                                    ` : ''}
                                    ${location ? `
                                        <div class="template-slide__date-item">
                                            <dt>Ort</dt>
                                            <dd>${location}</dd>
                                        </div>
                                    ` : ''}
                                </dl>
                            ` : ''}
                        </article>
                    `;
                }

                if (preset === 'announcement') {
                    return `
                        <article class="template-slide template-slide--announcement template-slide--${theme}">
                            <div class="template-slide__announcement">
                                ${label ? `<p class="template-slide__label">${label}</p>` : ''}
                                ${title ? `<h1 class="template-slide__title">${title}</h1>` : ''}
                                ${message ? `<p class="template-slide__message">${message}</p>` : ''}
                                ${footer ? `<p class="template-slide__footer">${footer}</p>` : ''}
                            </div>
                        </article>
                    `;
                }

                if (preset === 'list') {
                    const items = Array.isArray(template?.items) ? template.items : [];
                    const cards = items.map((item, index) => {
                        const cardMeta = this.escapeHtml(item?.meta || '');
                        const cardTitle = this.escapeHtml(item?.title || '');
                        const cardText = this.escapeHtml(item?.text || '');

                        return `
                            <li class="template-slide__card" style="--card-index: ${index}">
                                ${cardMeta ? `<p class="template-slide__card-meta">${cardMeta}</p>` : ''}
                                ${cardTitle ? `<h2 class="template-slide__card-title">${cardTitle}</h2>` : ''}
                                ${cardText ? `<p class="template-slide__card-text">${cardText}</p>` : ''}
                            </li>
                        `;
                    }).join('');

                    return `
                        <article class="template-slide template-slide--list template-slide--${theme}">
                            <div class="template-slide__list">
                                <header class="template-slide__list-head">
                                    ${label ? `<p class="template-slide__label">${label}</p>` : ''}
                                    ${title ? `<h1 class="template-slide__title">${title}</h1>` : ''}
                                    ${message ? `<p class="template-slide__message">${message}</p>` : ''}
                                </header>
                                ${cards ? `<ol class="template-slide__cards" data-count="${items.length}">${cards}</ol>` : ''}
                                ${footer ? `<p class="template-slide__footer">${footer}</p>` : ''}
                            </div>
                        </article>
                    `;
                }

                if (preset === 'compact_info') {
                    return `
                        <article class="template-slide template-slide--compact_info template-slide--${theme}">
                            <div class="template-slide__compact">
                                ${label ? `<p class="template-slide__label">${label}</p>` : ''}
                                ${highlight ? `<p class="template-slide__highlight">${highlight}</p>` : ''}
                                ${title ? `<h1 class="template-slide__title">${title}</h1>` : ''}
                                ${message ? `<p class="template-slide__message">${message}</p>` : ''}
                                ${footer ? `<p class="template-slide__footer">${footer}</p>` : ''}
                            </div>
                        </article>
                    `;
                }
            },

            /**
             * KPI cards: big number (counts up), unit, label and the change
             * against the comparison value (tone calculated on the server).
             */
            renderKpis(kpis) {
                if (!kpis.length) {
                    return '';
                }

                const arrows = { up: '▲', down: '▼', flat: '▶' };
                const cards = kpis.map((kpi) => {
                    const counts = typeof kpi.number === 'number';
                    const value = this.escapeHtml(kpi.value || '');
                    const compareText = [kpi.compare_label, kpi.compare_value]
                        .filter(Boolean)
                        .map((part) => this.escapeHtml(part))
                        .join(' ');

                    return `
                        <li class="template-slide__kpi" data-figure>
                            <p class="template-slide__kpi-label">${this.escapeHtml(kpi.label || '')}</p>
                            <p class="template-slide__kpi-value">
                                <span ${counts ? `data-count-to="${kpi.number}" data-decimals="${kpi.decimals || 0}"` : ''}>${value}</span>
                                ${kpi.unit ? `<span class="template-slide__kpi-unit">${this.escapeHtml(kpi.unit)}</span>` : ''}
                            </p>
                            ${kpi.delta ? `
                                <p class="template-slide__kpi-compare template-slide__kpi-compare--${kpi.tone}">
                                    <span class="template-slide__kpi-delta">${arrows[kpi.trend] || ''} ${this.escapeHtml(kpi.delta)}</span>
                                    ${compareText ? `<span>ggü. ${compareText}</span>` : ''}
                                </p>
                            ` : (compareText ? `<p class="template-slide__kpi-compare"><span>${compareText}</span></p>` : '')}
                        </li>
                    `;
                }).join('');

                return `<ul class="template-slide__kpis" data-count="${kpis.length}">${cards}</ul>`;
            },

            /**
             * Bars or half-circle gauges between min and max.
             */
            renderMeters(meters, style) {
                if (!meters.length) {
                    return '';
                }

                const esc = (value) => this.escapeHtml(String(value ?? ''));

                if (style === 'gauges') {
                    const gauges = meters.map((meter) => {
                        const offset = (100 - meter.ratio * 100).toFixed(2);
                        const sub = meter.display === 'percent' ? '' : `max. ${esc(meter.max_text)}`;

                        return `
                            <li class="template-slide__meter template-slide__meter--gauge template-slide__meter--${meter.tone}" data-figure>
                                <svg class="template-slide__gauge" viewBox="0 0 200 122" aria-hidden="true">
                                    <path class="template-slide__gauge-track" d="M 20 100 A 80 80 0 0 1 180 100" pathLength="100" />
                                    <path class="template-slide__gauge-fill" d="M 20 100 A 80 80 0 0 1 180 100" pathLength="100"
                                        stroke-dasharray="100 100" stroke-dashoffset="${offset}" data-offset="${offset}" />
                                    <text class="template-slide__gauge-limit" x="20" y="120" text-anchor="middle">${esc(meter.min_text)}</text>
                                    <text class="template-slide__gauge-limit" x="180" y="120" text-anchor="middle">${esc(meter.max_text)}</text>
                                </svg>
                                <p class="template-slide__gauge-value">${esc(meter.value_text)}<small>${sub}</small></p>
                                <p class="template-slide__meter-label">${esc(meter.label)}</p>
                            </li>
                        `;
                    }).join('');

                    return `<ul class="template-slide__meters template-slide__meters--gauges" data-count="${meters.length}">${gauges}</ul>`;
                }

                const bars = meters.map((meter) => `
                    <li class="template-slide__meter template-slide__meter--bar template-slide__meter--${meter.tone}" data-figure>
                        <div class="template-slide__meter-head">
                            <span class="template-slide__meter-label">${esc(meter.label)}</span>
                            <span class="template-slide__meter-value">${esc(meter.text)}</span>
                        </div>
                        <div class="template-slide__meter-track">
                            <div class="template-slide__meter-fill" style="transform: scaleX(${meter.ratio})" data-ratio="${meter.ratio}"></div>
                        </div>
                        <div class="template-slide__meter-scale">
                            <span>${esc(meter.min_text)}</span>
                            <span>${esc(meter.max_text)}</span>
                        </div>
                    </li>
                `).join('');

                return `<ul class="template-slide__meters template-slide__meters--bars" data-count="${meters.length}">${bars}</ul>`;
            },

            /**
             * Kennzahlen / Auslastung: figures appear one after another; numbers
             * count up, bars and gauges fill. Without animation everything is
             * already rendered in its final state.
             */
            animateFigures(figures, configuredDuration) {
                const leadMs = 700;
                const growMs = 1400;
                const stepMs = Math.min(1200, Math.max(300, (configuredDuration * 0.45) / figures.length));
                const animations = [];
                const frames = [];
                const format = (number, decimals) => number.toLocaleString('de-DE', {
                    minimumFractionDigits: decimals,
                    maximumFractionDigits: decimals,
                });

                figures.forEach((figure, index) => {
                    const delay = leadMs + index * stepMs;

                    animations.push(figure.animate(
                        [
                            { opacity: 0, transform: 'translateY(1.2rem)' },
                            { opacity: 1, transform: 'translateY(0)' },
                        ],
                        { duration: 600, delay, easing: 'cubic-bezier(0.2, 0.7, 0.2, 1)', fill: 'both' }
                    ));

                    const fill = figure.querySelector('.template-slide__meter-fill');
                    if (fill) {
                        animations.push(fill.animate(
                            [{ transform: 'scaleX(0)' }, { transform: `scaleX(${fill.dataset.ratio})` }],
                            { duration: growMs, delay, easing: 'cubic-bezier(0.3, 0.8, 0.3, 1)', fill: 'both' }
                        ));
                    }

                    const arc = figure.querySelector('.template-slide__gauge-fill');
                    if (arc) {
                        animations.push(arc.animate(
                            [{ strokeDashoffset: 100 }, { strokeDashoffset: Number(arc.dataset.offset) }],
                            { duration: growMs, delay, easing: 'cubic-bezier(0.3, 0.8, 0.3, 1)', fill: 'both' }
                        ));
                    }

                    const counter = figure.querySelector('[data-count-to]');
                    if (counter) {
                        const target = Number(counter.dataset.countTo);
                        const decimals = Number(counter.dataset.decimals || 0);
                        const finalText = counter.textContent;
                        const start = performance.now() + delay;
                        counter.textContent = format(0, decimals);

                        const tick = (now) => {
                            const progress = Math.min(1, Math.max(0, (now - start) / growMs));
                            const eased = 1 - Math.pow(1 - progress, 3);
                            counter.textContent = progress >= 1 ? finalText : format(target * eased, decimals);
                            if (progress < 1) {
                                frames.push(requestAnimationFrame(tick));
                            }
                        };
                        frames.push(requestAnimationFrame(tick));
                        animations.push({ cancel: () => { counter.textContent = finalText; } });
                    }
                });

                return {
                    cancel: () => {
                        frames.forEach((frame) => cancelAnimationFrame(frame));
                        animations.forEach((animation) => animation.cancel());
                    },
                };
            },

            escapeHtml(value) {
                return String(value || '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            },

            formatTemplateDate(value) {
                if (!value) {
                    return '';
                }

                const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})$/);
                const parsed = match
                    ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
                    : new Date(value);

                if (Number.isNaN(parsed.getTime())) {
                    return this.escapeHtml(value);
                }

                return new Intl.DateTimeFormat('de-DE', {
                    weekday: 'long',
                    day: '2-digit',
                    month: 'long',
                    year: 'numeric',
                    timeZone: 'Europe/Berlin',
                }).format(parsed);
            },

            formatTemplateDateShort(value) {
                if (!value) {
                    return '';
                }

                const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})$/);
                const parsed = match
                    ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
                    : new Date(value);

                if (Number.isNaN(parsed.getTime())) {
                    return this.escapeHtml(value);
                }

                return new Intl.DateTimeFormat('de-DE', {
                    day: '2-digit',
                    month: '2-digit',
                    year: 'numeric',
                    timeZone: 'Europe/Berlin',
                }).format(parsed);
            },

            formatTemplateTimeLabel(value) {
                if (!value) {
                    return '';
                }

                const match = String(value).match(/^(\d{1,2}):(\d{2})/);
                if (!match) {
                    return this.escapeHtml(value);
                }

                const hours = String(Number(match[1]));
                const minutes = match[2];

                return `${hours}:${minutes}`;
            },

            formatTemplateTimeRange(start, end) {
                const startLabel = this.formatTemplateTimeLabel(start);
                const endLabel = this.formatTemplateTimeLabel(end);

                if (startLabel && endLabel) {
                    return `${startLabel} bis ${endLabel}`;
                }

                return startLabel || endLabel;
            },

            formatEventDate(eventOrDate) {
                const event = typeof eventOrDate === 'object' && eventOrDate !== null
                    ? eventOrDate
                    : { date: eventOrDate };

                if (!event.date && !event.start_timestamp) {
                    return 'Kein Datum';
                }

                const parsed = event.start_timestamp
                    ? new Date(Number(event.start_timestamp) * 1000)
                    : (() => {
                        const match = String(event.date).match(/^(\d{4})-(\d{2})-(\d{2})$/);
                        return match
                            ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
                            : new Date(event.date);
                    })();
                if (Number.isNaN(parsed.getTime())) {
                    return event.date || 'Kein Datum';
                }

                return new Intl.DateTimeFormat('de-DE', {
                    weekday: 'long',
                    day: 'numeric',
                    month: 'long',
                    timeZone: 'Europe/Berlin',
                }).format(parsed);
            },

            formatEventTimeRange(event) {
                if (!event.time) {
                    return '';
                }

                return event.end_time ? `${event.time} - ${event.end_time}` : event.time;
            },

            /**
             * Christmas tree slide: approved greetings hang as baubles.
             * Hang points are in SVG viewBox coordinates (0 0 600 800); each round
             * picks random free points, so the baubles "move" between rounds.
             */
            treeHangPoints: [
                { x: 240, y: 250 }, { x: 300, y: 238 }, { x: 360, y: 250 },
                { x: 250, y: 312 }, { x: 350, y: 312 },
                { x: 185, y: 382 }, { x: 260, y: 372 }, { x: 340, y: 372 }, { x: 415, y: 382 },
                { x: 215, y: 440 }, { x: 300, y: 450 }, { x: 385, y: 440 },
                { x: 135, y: 508 }, { x: 215, y: 498 }, { x: 300, y: 505 }, { x: 385, y: 498 }, { x: 465, y: 508 },
                { x: 150, y: 590 }, { x: 235, y: 580 }, { x: 320, y: 592 }, { x: 405, y: 582 }, { x: 455, y: 598 },
            ],

            treeBallColors: ['#ec665c', '#fcce4c', '#738de0', '#bb7abc', '#f1f1f1', '#ef8a5b'],

            // Light garlands as quadratic curves [start, control, end]
            treeGarlands: [
                [[232, 205], [300, 238], [368, 200]],
                [[196, 330], [300, 372], [408, 322]],
                [[150, 465], [300, 520], [452, 455]],
                [[104, 612], [300, 680], [500, 600]],
            ],

            /**
             * Deterministic pseudo random number in [0, 1) – keeps the low-poly facets stable
             */
            treeNoise(seed) {
                const value = Math.sin(seed * 127.1 + 311.7) * 43758.5453;
                return value - Math.floor(value);
            },

            treeGreens: ['#6aae74', '#57a065', '#489158', '#3c814c', '#317142', '#276237', '#1e522d', '#16431f'],

            /**
             * Low-poly tier: the tier triangle is split into a jittered triangle grid,
             * each facet gets a green by its position (light from top left) plus noise.
             */
            treeTierMarkup(apexY, baseY, halfWidth, tier) {
                const rows = tier === 1 ? 3 : 4;
                const points = [];

                for (let row = 0; row <= rows; row++) {
                    const y = apexY + ((baseY - apexY) * row) / rows;
                    const rowHalf = (halfWidth * row) / rows;
                    const line = [];

                    for (let i = 0; i <= row; i++) {
                        let x = row === 0 ? 300 : 300 - rowHalf + (2 * rowHalf * i) / row;
                        let py = y;
                        const isEdge = i === 0 || i === row;
                        if (!isEdge) {
                            x += (this.treeNoise(tier * 97 + row * 13 + i) - 0.5) * (rowHalf / row) * 0.7;
                        }
                        if (row > 0 && row < rows && !isEdge) {
                            py += (this.treeNoise(tier * 53 + row * 7 + i * 3) - 0.5) * ((baseY - apexY) / rows) * 0.45;
                        }
                        line.push([x, py]);
                    }
                    points.push(line);
                }

                const facets = [];
                const facet = (a, b, c, seed) => {
                    const cx = (a[0] + b[0] + c[0]) / 3;
                    const cy = (a[1] + b[1] + c[1]) / 3;
                    const side = (cx - 300) / halfWidth; // -1 (left, lit) … 1 (right, shade)
                    const depth = (cy - apexY) / (baseY - apexY);
                    const shade = 2.4 + side * 2.8 + depth * 0.9 + (this.treeNoise(seed) - 0.5) * 3.2;
                    const color = this.treeGreens[Math.max(0, Math.min(this.treeGreens.length - 1, Math.round(shade)))];
                    const pts = [a, b, c].map(([x, y]) => `${x.toFixed(1)},${y.toFixed(1)}`).join(' ');
                    facets.push(`<polygon points="${pts}" fill="${color}" stroke="${color}"></polygon>`);
                };

                for (let row = 0; row < rows; row++) {
                    for (let i = 0; i <= row; i++) {
                        facet(points[row][i], points[row + 1][i], points[row + 1][i + 1], tier * 31 + row * 11 + i);
                        if (i < row) {
                            facet(points[row][i], points[row][i + 1], points[row + 1][i + 1], tier * 41 + row * 17 + i);
                        }
                    }
                }

                return `<g class="tree-tier">${facets.join('')}</g>`;
            },

            /**
             * Low-poly star: triangles from the centre, alternating light and dark gold
             */
            treeStarMarkup(cx, cy, outer, inner) {
                const corners = Array.from({ length: 10 }, (_, k) => {
                    const angle = -Math.PI / 2 + (k * Math.PI) / 5;
                    const radius = k % 2 === 0 ? outer : inner;
                    return [cx + Math.cos(angle) * radius, cy + Math.sin(angle) * radius];
                });

                return corners.map((point, k) => {
                    const next = corners[(k + 1) % 10];
                    const color = k % 2 === 0 ? '#fde7a5' : '#eab51d';
                    return `<polygon points="${cx},${cy} ${point[0].toFixed(1)},${point[1].toFixed(1)} ${next[0].toFixed(1)},${next[1].toFixed(1)}" fill="${color}" stroke="${color}"></polygon>`;
                }).join('');
            },

            /**
             * Faceted bauble (octagon "gem"); facets are lit from the top left
             */
            treeBaubleFacets(centerY, radius) {
                const sides = 8;
                const core = [-radius * 0.28, centerY - radius * 0.3];
                const corners = Array.from({ length: sides }, (_, k) => {
                    const angle = (k * 2 * Math.PI) / sides + Math.PI / sides;
                    return [Math.cos(angle) * radius, centerY + Math.sin(angle) * radius];
                });
                const light = Math.atan2(-0.75, -0.65);

                const outline = corners.map(([x, y]) => `${x.toFixed(1)},${y.toFixed(1)}`).join(' ');
                const facets = corners.map((point, k) => {
                    const next = corners[(k + 1) % sides];
                    const mid = Math.atan2((point[1] + next[1]) / 2 - centerY, (point[0] + next[0]) / 2);
                    const lit = Math.cos(mid - light);
                    const fill = lit >= 0 ? '#ffffff' : '#000000';
                    const opacity = lit >= 0 ? lit * 0.42 : -lit * 0.34;
                    return `<polygon points="${core[0].toFixed(1)},${core[1].toFixed(1)} ${point[0].toFixed(1)},${point[1].toFixed(1)} ${next[0].toFixed(1)},${next[1].toFixed(1)}" fill="${fill}" fill-opacity="${opacity.toFixed(2)}"></polygon>`;
                }).join('');

                return { outline, facets };
            },

            treeGarlandMarkup() {
                return this.treeGarlands.map(([[x0, y0], [cx, cy], [x1, y1]], row) => {
                    const lights = [];
                    for (let step = 0; step <= 8; step++) {
                        const t = step / 8;
                        const x = (1 - t) ** 2 * x0 + 2 * (1 - t) * t * cx + t ** 2 * x1;
                        const y = (1 - t) ** 2 * y0 + 2 * (1 - t) * t * cy + t ** 2 * y1;
                        lights.push(`<circle class="tree-light" cx="${x.toFixed(1)}" cy="${y.toFixed(1)}" r="4.5" style="animation-delay:${((step * 3 + row) % 7) * 0.4}s"></circle>`);
                    }

                    return `<path class="tree-garland" d="M${x0} ${y0} Q${cx} ${cy} ${x1} ${y1}"></path>${lights.join('')}`;
                }).join('');
            },

            renderChristmasTreeSlide(tree) {
                const title = this.escapeHtml(tree?.title || 'Frohe Weihnachten!');
                const subtitle = this.escapeHtml(tree?.subtitle || '');
                const qrLabel = this.escapeHtml(tree?.qr_label || 'Schick uns deinen Gruß!');
                const count = (tree?.greetings || []).length;
                const countText = count === 0
                    ? 'Noch hängt hier kein Gruß – sei die erste Kugel am Baum!'
                    : `${count} ${count === 1 ? 'Gruß hängt' : 'Grüße hängen'} schon am Baum`;
                // QR code SVG is generated server-side by Kirby from the panel link
                const qr = typeof tree?.qr === 'string' && tree.qr.startsWith('<svg') ? tree.qr : '';

                return `
                    <div class="tree-slide${count === 0 ? ' tree-slide--empty' : ''}">
                        <div class="tree-slide__glow" aria-hidden="true"></div>
                        <div class="tree-slide__snow" aria-hidden="true"></div>
                        <div class="tree-slide__stage">
                            <svg class="tree-slide__svg" viewBox="0 0 600 800" role="img" aria-label="Weihnachtsbaum mit ${count} Grüßen">
                                <defs>
                                    <filter id="tree-glow" x="-200%" y="-200%" width="500%" height="500%">
                                        <feGaussianBlur stdDeviation="5" result="blur"></feGaussianBlur>
                                        <feMerge><feMergeNode in="blur"></feMergeNode><feMergeNode in="SourceGraphic"></feMergeNode></feMerge>
                                    </filter>
                                </defs>
                                <ellipse class="tree-slide__ground" cx="300" cy="752" rx="230" ry="18"></ellipse>
                                <polygon class="tree-slide__trunk tree-slide__trunk--light" points="300,672 282,676 284,752 300,752"></polygon>
                                <polygon class="tree-slide__trunk tree-slide__trunk--dark" points="300,672 318,676 316,752 300,752"></polygon>
                                ${this.treeTierMarkup(410, 670, 255, 4)}
                                ${this.treeTierMarkup(300, 530, 210, 3)}
                                ${this.treeTierMarkup(200, 400, 160, 2)}
                                ${this.treeTierMarkup(110, 270, 105, 1)}
                                <g class="tree-slide__lights" filter="url(#tree-glow)">${this.treeGarlandMarkup()}</g>
                                <g class="tree-slide__star" filter="url(#tree-glow)">${this.treeStarMarkup(300, 94, 38, 16)}</g>
                                <g class="tree-slide__balls"></g>
                            </svg>
                        </div>
                        <div class="tree-slide__aside">
                            <header class="tree-slide__header">
                                <p class="tree-slide__eyebrow">Weihnachtsgrüße</p>
                                <h1 class="tree-slide__title">${title}</h1>
                                ${subtitle ? `<p class="tree-slide__subtitle">${subtitle}</p>` : ''}
                            </header>
                            <figure class="tree-card" aria-live="polite">
                                <span class="tree-card__mark" aria-hidden="true">“</span>
                                <blockquote class="tree-card__text"></blockquote>
                                <figcaption class="tree-card__name"></figcaption>
                            </figure>
                            <div class="tree-progress" aria-hidden="true"></div>
                            <footer class="tree-slide__footer">
                                ${qr ? `<div class="tree-qr">${qr}</div>` : ''}
                                <div class="tree-slide__cta">
                                    ${qr ? `<p class="tree-slide__cta-title">${qrLabel}</p><p class="tree-slide__cta-text">Code scannen und mitmachen</p>` : ''}
                                    <p class="tree-slide__count">${countText}</p>
                                </div>
                            </footer>
                        </div>
                    </div>
                `;
            },

            /**
             * Goslarer Horoskope: all signs are rendered on top of each other
             * (so fitSlides sizes the text for the longest one), the player
             * then shows a few of them per pass (startHoroscope).
             */
            renderHoroscopeSlide(horoscope, scheme) {
                const theme = scheme === 'light' ? 'light' : 'dark';
                const signs = horoscope?.signs || [];

                if (signs.length === 0) {
                    return `<div class="template-slide template-slide--${theme} horoscope-slide horoscope-slide--empty">
                        <p class="template-slide__label">Goslarer Horoskope</p>
                        <p class="horoscope-slide__date">Heute sind keine Horoskope da.</p>
                    </div>`;
                }

                const max = horoscope.attribute_max || 8;
                const qr = typeof horoscope.qr === 'string' && horoscope.qr.startsWith('<svg') ? horoscope.qr : '';
                const cards = signs.map((sign, index) => {
                    const meta = [sign.zodiac, sign.span].filter(Boolean).map((part) => this.escapeHtml(part)).join(' · ');
                    const attributes = (sign.attributes || []).map((attribute) => {
                        const pips = Array.from({ length: max }, (_, i) => `<i${i < attribute.value ? ' class="is-on"' : ''}></i>`).join('');

                        return `<div class="horoscope-card__attribute">
                            <dt>${this.escapeHtml(attribute.label)}</dt>
                            <dd aria-label="${attribute.value} von ${max}">${pips}</dd>
                        </div>`;
                    }).join('');

                    return `<article class="horoscope-card" data-index="${index}">
                        <img class="horoscope-card__image" src="${this.escapeHtml(sign.image || '')}" alt="">
                        <div class="horoscope-card__body">
                            <h1 class="horoscope-card__name">${this.escapeHtml(sign.name || sign.zodiac || '')}</h1>
                            ${meta ? `<p class="horoscope-card__meta">${meta}</p>` : ''}
                            <p class="horoscope-card__text">${this.escapeHtml(sign.text || '')}</p>
                            ${attributes ? `<dl class="horoscope-card__attributes">${attributes}</dl>` : ''}
                        </div>
                    </article>`;
                }).join('');

                return `
                    <div class="template-slide template-slide--${theme} horoscope-slide">
                        <header class="horoscope-slide__head">
                            <p class="template-slide__label">Goslarer Horoskope</p>
                            <p class="horoscope-slide__date">${this.escapeHtml(horoscope.date_label || '')}</p>
                        </header>
                        <div class="horoscope-slide__deck">${cards}</div>
                        <footer class="horoscope-slide__footer">
                            <div class="horoscope-slide__progress" aria-hidden="true"></div>
                            ${qr ? `<div class="horoscope-slide__app">
                                <div class="horoscope-slide__qr">${qr}</div>
                                <div class="horoscope-slide__app-text">
                                    <p class="horoscope-slide__app-title">${this.escapeHtml(horoscope.qr_title || '')}</p>
                                    <p class="horoscope-slide__app-hint">${this.escapeHtml(horoscope.qr_text || '')}</p>
                                </div>
                            </div>` : ''}
                        </footer>
                    </div>
                `;
            },

            /**
             * Shows the next few signs of the day, one after another. The first
             * pass starts at a sign derived from the clock, every further pass
             * continues where the last one stopped, so over the day every sign
             * comes up. Returns a handle with cancel().
             */
            startHoroscope(slideEl, configuredDuration) {
                const horoscope = slideEl.horoscopeData || {};
                const cards = Array.from(slideEl.querySelectorAll('.horoscope-card'));
                const progress = slideEl.querySelector('.horoscope-slide__progress');
                const timers = [];
                const handle = {
                    cancel() {
                        timers.forEach((timer) => clearTimeout(timer));
                    },
                };

                if (cards.length === 0) {
                    return handle;
                }

                const slideId = slideEl.dataset.slideId;
                const count = Math.min(Math.max(1, horoscope.signs_per_round || 2), cards.length);
                const cursor = this.state.horoscopeCursor[slideId]
                    ?? (Math.floor(Date.now() / 60000) * count) % cards.length;
                const batch = Array.from({ length: count }, (_, i) => (cursor + i) % cards.length);
                this.state.horoscopeCursor[slideId] = (cursor + count) % cards.length;

                if (progress) {
                    progress.innerHTML = batch.map(() => '<span></span>').join('');
                }
                const steps = progress ? Array.from(progress.children) : [];
                const stepMs = configuredDuration / count;

                const show = (step) => {
                    cards.forEach((card, index) => card.classList.toggle('is-active', index === batch[step]));
                    steps.forEach((dot, index) => {
                        dot.classList.toggle('is-done', index < step);
                        dot.classList.toggle('is-active', index === step);
                    });
                    steps[step]?.style.setProperty('--step-duration', `${stepMs}ms`);
                };

                show(0);
                for (let step = 1; step < count; step++) {
                    timers.push(setTimeout(() => show(step), step * stepMs));
                }

                return handle;
            },

            treeBallMarkup(greeting, point, color, index) {
                const stringLength = 22 + (index % 3) * 9;
                const radius = 25;
                const centerY = stringLength + radius;
                const gem = this.treeBaubleFacets(centerY, radius);
                const initial = this.escapeHtml((greeting.name || '?').trim().charAt(0).toUpperCase());

                return `
                    <g class="tree-ball" transform="translate(${point.x} ${point.y})" data-index="${index}" style="--ball-color:${color}">
                        <g class="tree-ball__drop">
                            <g class="tree-ball__swing" style="animation-delay:-${(index * 0.7).toFixed(1)}s">
                                <line class="tree-ball__string" x1="0" y1="0" x2="0" y2="${stringLength}"></line>
                                <g class="tree-ball__orb" style="transform-origin:0px ${centerY}px">
                                    <circle class="tree-ball__halo" cx="0" cy="${centerY}" r="${radius + 10}"></circle>
                                    <rect class="tree-ball__cap" x="-6" y="${stringLength - 4}" width="12" height="8" rx="2"></rect>
                                    <polygon class="tree-ball__body" points="${gem.outline}" fill="${color}"></polygon>
                                    ${gem.facets}
                                    <text class="tree-ball__initial" x="0" y="${centerY}" dy="0.35em">${initial}</text>
                                </g>
                            </g>
                        </g>
                    </g>
                `;
            },

            /**
             * Runs one round on the tree: baubles swing in at random points,
             * each greeting is shown in turn, then the baubles are taken off again
             * so the next round can hang the next greetings elsewhere.
             * Returns a handle with cancel() (stored in state.activeAnimation).
             */
            startChristmasTree(slideEl, configuredDuration) {
                const tree = slideEl.treeData || {};
                const greetings = tree.greetings || [];
                const layer = slideEl.querySelector('.tree-slide__balls');
                const card = slideEl.querySelector('.tree-card');
                const progress = slideEl.querySelector('.tree-progress');
                const timers = [];
                const animations = [];
                const handle = {
                    cancel() {
                        timers.forEach((timer) => clearTimeout(timer));
                        animations.forEach((animation) => animation.cancel());
                    },
                };

                if (!layer || !card) {
                    return handle;
                }

                layer.innerHTML = '';
                card.classList.remove('is-visible');

                if (greetings.length === 0) {
                    return handle;
                }

                const slideId = slideEl.dataset.slideId;
                const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                const count = Math.min(Math.max(1, tree.visible_balls || 6), greetings.length, this.treeHangPoints.length);
                const cursor = (this.state.treeCursor[slideId] || 0) % greetings.length;
                const batch = Array.from({ length: count }, (_, i) => greetings[(cursor + i) % greetings.length]);
                const colorOf = (i) => this.treeBallColors[(cursor + i) % this.treeBallColors.length];
                this.state.treeCursor[slideId] = (cursor + count) % greetings.length;

                const points = this.pickTreePoints(count, this.state.treeLastPoints[slideId] || []);
                this.state.treeLastPoints[slideId] = points;

                layer.innerHTML = batch
                    .map((greeting, i) => this.treeBallMarkup(greeting, this.treeHangPoints[points[i]], colorOf(i), i))
                    .join('');
                if (progress) {
                    progress.innerHTML = batch.map(() => '<span><i></i></span>').join('');
                }

                const balls = Array.from(layer.querySelectorAll('.tree-ball'));
                const dots = progress ? Array.from(progress.children) : [];
                const animate = (el, frames, options) => {
                    const animation = el.animate(frames, options);
                    animations.push(animation);
                    return animation;
                };

                // 1) swing in
                const introMs = reducedMotion ? 600 : 1400;
                balls.forEach((ball, i) => {
                    const drop = ball.querySelector('.tree-ball__drop');
                    animate(drop, reducedMotion
                        ? [{ opacity: 0 }, { opacity: 1 }]
                        : [
                            { transform: 'translateY(-260px)', opacity: 0 },
                            { transform: 'translateY(12px)', opacity: 1, offset: 0.7 },
                            { transform: 'translateY(0)', opacity: 1 },
                        ], {
                        duration: introMs - 300,
                        delay: i * 70,
                        easing: 'cubic-bezier(.25,.8,.35,1)',
                        fill: 'backwards',
                    });
                });

                // 2) show greetings one after another
                const outroMs = reducedMotion ? 500 : 1100;
                const available = Math.max(configuredDuration - introMs - outroMs, count * 2500);
                const perGreeting = Math.min((tree.seconds_per_greeting || 6) * 1000, available / count);
                const textEl = card.querySelector('.tree-card__text');
                const nameEl = card.querySelector('.tree-card__name');

                batch.forEach((greeting, i) => {
                    timers.push(setTimeout(() => {
                        balls.forEach((ball) => ball.classList.toggle('is-active', ball === balls[i]));
                        dots.forEach((dot, d) => dot.classList.toggle('is-done', d < i));
                        if (dots[i]) {
                            progress.style.setProperty('--tree-progress-accent', colorOf(i));
                            animate(dots[i].firstElementChild, [{ transform: 'scaleX(0)' }, { transform: 'scaleX(1)' }], {
                                duration: perGreeting,
                                easing: 'linear',
                                fill: 'forwards',
                            });
                        }
                        card.classList.remove('is-visible');
                        timers.push(setTimeout(() => {
                            textEl.innerHTML = this.escapeHtml(greeting.text).replace(/\n/g, '<br>');
                            nameEl.textContent = greeting.name || '';
                            card.style.setProperty('--tree-card-accent', colorOf(i));
                            card.classList.toggle('tree-card--long', (greeting.text || '').length > 90);
                            card.classList.add('is-visible');
                        }, 250));
                    }, introMs + i * perGreeting));
                });

                // 3) take the baubles off again (re-hang in the next round)
                timers.push(setTimeout(() => {
                    card.classList.remove('is-visible');
                    balls.forEach((ball, i) => {
                        ball.classList.remove('is-active');
                        animate(ball.querySelector('.tree-ball__drop'), reducedMotion
                            ? [{ opacity: 1 }, { opacity: 0 }]
                            : [
                                { transform: 'translateY(0)', opacity: 1 },
                                { transform: 'translateY(8px)', opacity: 1, offset: 0.25 },
                                { transform: 'translateY(-220px)', opacity: 0 },
                            ], {
                            duration: outroMs - 150,
                            delay: i * 40,
                            easing: 'ease-in',
                            fill: 'forwards',
                        });
                    });
                }, Math.max(introMs, configuredDuration - outroMs)));

                return handle;
            },

            /**
             * Random, distinct hang points that keep the baubles apart;
             * prefers points not used in the last round.
             */
            pickTreePoints(count, lastPoints, minDistance = 95) {
                const shuffle = (list) => {
                    const copy = [...list];
                    for (let i = copy.length - 1; i > 0; i--) {
                        const j = Math.floor(Math.random() * (i + 1));
                        [copy[i], copy[j]] = [copy[j], copy[i]];
                    }
                    return copy;
                };
                const all = this.treeHangPoints.map((_, index) => index);
                const fresh = shuffle(all.filter((index) => !lastPoints.includes(index)));
                const used = shuffle(all.filter((index) => lastPoints.includes(index)));

                const candidates = [...fresh, ...used];
                const picked = [];
                const farEnough = (index) => picked.every((other) => {
                    const a = this.treeHangPoints[index];
                    const b = this.treeHangPoints[other];
                    return Math.hypot(a.x - b.x, a.y - b.y) >= minDistance;
                });

                candidates.forEach((index) => {
                    if (picked.length < count && farEnough(index)) {
                        picked.push(index);
                    }
                });
                candidates.forEach((index) => {
                    if (picked.length < count && !picked.includes(index)) {
                        picked.push(index);
                    }
                });

                return picked;
            },

          /**
           * Render Canva slide
           */
          renderCanvaSlide(canva) {
            if (!canva || !canva.embed_url) {
              return '<p>Kein Canva-Design hinterlegt</p>';
            }

            return `
        <iframe
            class="canva-embed"
            src="${this.escapeHtml(canva.embed_url)}"
            frameborder="0"
            scrolling="no"
            allowfullscreen

        ></iframe>
    `;
          },
            /**
             * Render video slide
             */
            renderVideoSlide(video) {
                if (video.source === 'upload') {
                    return `
                        <video
                            ${video.autoplay ? 'autoplay' : ''}
                            ${video.muted ? 'muted' : ''}
                            ${video.loop ? 'loop' : ''}
                            controls
                        >
                            <source src="${video.url}" type="${video.type}">
                            Your browser does not support video playback.
                        </video>
                    `;
                } else {
                    // Embed iframe (simplified, can be enhanced with proper embed detection)
                    return `<iframe src="${video.embed_url}" width="100%" height="100%" frameborder="0" allowfullscreen></iframe>`;
                }
            },

            /**
             * Render calendar slide
             */
            renderCalendarSlide(calendar) {
                if (!calendar.events || calendar.events.length === 0) {
                    if (calendar.error) {
                        return `<div class="calendar-error"><p>Kalenderfehler: ${calendar.error}</p></div>`;
                    }
                    return '<div class="calendar-empty"><p>Keine bevorstehenden Termine</p></div>';
                }

                const layoutClass = `calendar-${calendar.layout || 'list'}`;

                if (calendar.layout === 'grid') {
                    return this.renderCalendarGrid(calendar.events);
                } else if (calendar.layout === 'agenda') {
                    return this.renderCalendarAgenda(calendar.events);
                } else {
                    return this.renderCalendarList(calendar.events);
                }
            },

            /**
             * Render calendar as list
             */
            renderCalendarList(events) {
                return `
                    <div class="calendar-list">
                        <h2 class="calendar-title">Termine</h2>
                        <div class="calendar-scroll-viewport">
                            <div class="calendar-scroll-track">
                                <ul class="event-list">
                                    ${events.map(event => `
                                        <li class="event-item">
                                            <div class="event-date-time">
                                                <span class="event-date">${this.formatEventDate(event)}</span>
                                                ${event.time ? `<span class="event-time">${this.formatEventTimeRange(event)}</span>` : ''}
                                            </div>
                                            <div class="event-details">
                                                <strong class="event-title">${event.title}</strong>
                                                ${event.location ? `<span class="event-location">${event.location}</span>` : ''}
                                                ${event.description ? `<p class="event-description">${event.description}</p>` : ''}
                                            </div>
                                        </li>
                                    `).join('')}
                                </ul>
                            </div>
                        </div>
                    </div>
                `;
            },

            /**
             * Render calendar as agenda
             */
            renderCalendarAgenda(events) {
                // Group events by date
                const grouped = {};
                events.forEach(event => {
                    const dateKey = this.formatEventDate(event);
                    if (!grouped[dateKey]) {
                        grouped[dateKey] = [];
                    }
                    grouped[dateKey].push(event);
                });

                const pages = this.buildAgendaPages(grouped);

                return `
                    <div class="calendar-agenda">
                        <h2 class="calendar-title">Terminplan</h2>
                        <div class="calendar-scroll-viewport">
                            <div class="calendar-scroll-track">
                                ${pages.map(page => `
                                    <section class="agenda-carousel-page">
                                        ${page.map(([date, dateEvents]) => `
                                            <div class="agenda-day">
                                                <h3 class="agenda-date">${date}</h3>
                                                <ul class="agenda-events">
                                                    ${dateEvents.map(event => `
                                                        <li class="agenda-event">
                                                            <div class="agenda-event-time">
                                                                ${event.time ? `<span class="event-time">${this.formatEventTimeRange(event)}</span>` : '<span class="event-time">Ganztägig</span>'}
                                                            </div>
                                                            <div class="agenda-event-details">
                                                                <span class="event-title">${event.title}</span>
                                                                ${event.location ? `<span class="event-location">${event.location}</span>` : ''}
                                                            </div>
                                                        </li>
                                                    `).join('')}
                                                </ul>
                                            </div>
                                        `).join('')}
                                    </section>
                                `).join('')}
                            </div>
                        </div>
                    </div>
                `;
            },

            buildAgendaPages(groupedEvents, maxItemsPerPage = 4) {
                const sourceDays = Object.entries(groupedEvents);
                const pages = [];
                let currentPage = [];
                let itemCount = 0;

                sourceDays.forEach(([date, events]) => {
                    const eventCount = events.length;

                    if (currentPage.length > 0 && itemCount + eventCount > maxItemsPerPage) {
                        pages.push(currentPage);
                        currentPage = [];
                        itemCount = 0;
                    }

                    currentPage.push([date, events]);
                    itemCount += eventCount;

                    if (itemCount >= maxItemsPerPage) {
                        pages.push(currentPage);
                        currentPage = [];
                        itemCount = 0;
                    }
                });

                if (currentPage.length > 0) {
                    pages.push(currentPage);
                }

                return pages.length > 0 ? pages : [sourceDays];
            },

            buildGridPages(events, maxItemsPerPage = 3) {
                const pages = [];
                for (let index = 0; index < events.length; index += maxItemsPerPage) {
                    pages.push(events.slice(index, index + maxItemsPerPage));
                }

                return pages.length > 0 ? pages : [[]];
            },

            /**
             * Render calendar as grid
             */
            renderCalendarGrid(events) {
                const pages = this.buildGridPages(events);

                return `
                    <div class="calendar-grid">
                        <h2 class="calendar-title">Termine</h2>
                        <div class="agenda-carousel-viewport">
                            <div class="agenda-carousel-track">
                                ${pages.map(page => `
                                    <section class="agenda-carousel-page">
                                        <div class="agenda-card-grid">
                                            ${page.map(event => `
                                                <article class="agenda-card">
                                                    <div class="agenda-card-meta">
                                                        <span class="agenda-card-date">${this.formatEventDate(event)}</span>
                                                        ${event.time ? `<span class="agenda-card-time">${this.formatEventTimeRange(event)}</span>` : ''}
                                                    </div>
                                                    <h3 class="agenda-card-title">${event.title}</h3>
                                                    ${event.location ? `<p class="agenda-card-location">${event.location}</p>` : ''}
                                                    ${event.description ? `<p class="agenda-card-description">${event.description}</p>` : ''}
                                                </article>
                                            `).join('')}
                                        </div>
                                    </section>
                                `).join('')}
                            </div>
                        </div>
                    </div>
                `;
            },

            /**
             * Start slide rotation
             */
            startRotation() {
                const slides = document.querySelectorAll('.signage-slide');

                if (slides.length === 0) {
                    console.warn('⚠️ No slides to rotate');
                    return;
                }

                this.showSlide(0);
            },

            /**
             * Show specific slide
             */
            showSlide(index) {
                const slides = document.querySelectorAll('.signage-slide');

                if (slides.length === 0) return;

                // Hide all slides
                slides.forEach(s => s.classList.remove('active'));

                // Show current slide
                const currentSlide = slides[index];
                currentSlide.classList.add('active');

                const configuredDuration = parseInt(currentSlide.dataset.duration) * 1000;
                this.startSlideAnimation(currentSlide, configuredDuration);

                // Schedule next slide
                this.state.currentSlideIndex = index;
                clearTimeout(this.state.slideTimeout);

                this.state.slideTimeout = setTimeout(() => {
                    const nextIndex = (index + 1) % slides.length;
                    this.showSlide(nextIndex);
                }, configuredDuration);
            },

            /**
             * List template: the cards appear one after another within the
             * first ~60 % of the slide and then stay, so the last card is
             * readable as long as the others were.
             */
            revealListCards(cards, configuredDuration) {
                const fadeMs = 700;
                const leadMs = 900;
                const revealWindow = Math.max(configuredDuration * 0.6 - leadMs, 0);
                const stepMs = cards.length > 1
                    ? Math.min(Math.max(revealWindow / (cards.length - 1), 400), 4000)
                    : 0;

                const animations = Array.from(cards).map((card, index) => card.animate(
                    [
                        { opacity: 0, transform: 'translateY(1.6rem)' },
                        { opacity: 1, transform: 'translateY(0)' },
                    ],
                    {
                        duration: fadeMs,
                        delay: leadMs + index * stepMs,
                        easing: 'cubic-bezier(0.2, 0.7, 0.2, 1)',
                        fill: 'both',
                    }
                ));

                return {
                    cancel: () => animations.forEach((animation) => animation.cancel()),
                };
            },

            startSlideAnimation(slideEl, configuredDuration) {
                if (this.state.activeAnimation) {
                    this.state.activeAnimation.cancel();
                    this.state.activeAnimation = null;
                }

                if (slideEl.treeData) {
                    this.state.activeAnimation = this.startChristmasTree(slideEl, configuredDuration);
                    return configuredDuration;
                }

                if (slideEl.horoscopeData) {
                    this.state.activeAnimation = this.startHoroscope(slideEl, configuredDuration);
                    return configuredDuration;
                }

                const figures = slideEl.querySelectorAll('[data-figure]');
                if (figures.length) {
                    this.state.activeAnimation = this.animateFigures(figures, configuredDuration);
                    return configuredDuration;
                }

                const listCards = slideEl.querySelectorAll('.template-slide__card');
                if (listCards.length) {
                    this.state.activeAnimation = this.revealListCards(listCards, configuredDuration);
                    return configuredDuration;
                }

                const carouselTrack = slideEl.querySelector('.agenda-carousel-track');
                const carouselPages = slideEl.querySelectorAll('.agenda-carousel-page');
                if (carouselTrack && carouselPages.length > 1) {
                    carouselTrack.style.transform = 'translateX(0)';
                    const pageCount = carouselPages.length;
                    const animationDuration = configuredDuration;
                    const frames = [];
                    const segmentDuration = animationDuration / pageCount;
                    const holdRatio = pageCount === 1 ? 1 : 0.78;
                    const trackStyles = window.getComputedStyle(carouselTrack);
                    const pageGap = parseFloat(trackStyles.columnGap || trackStyles.gap || '0') || 0;
                    const pageStep = carouselPages[0].offsetWidth + pageGap;

                    for (let index = 0; index < pageCount; index++) {
                        const transform = `translateX(-${index * pageStep}px)`;
                        const segmentStart = (segmentDuration * index) / animationDuration;
                        const holdOffset = Math.min(segmentStart + ((segmentDuration * holdRatio) / animationDuration), 1);
                        const transitionOffset = Math.min(((segmentDuration * (index + 1)) / animationDuration), 1);

                        frames.push({ transform, offset: segmentStart });
                        frames.push({ transform, offset: holdOffset });

                        if (index < pageCount - 1) {
                            frames.push({
                                transform: `translateX(-${(index + 1) * pageStep}px)`,
                                offset: transitionOffset,
                            });
                        }
                    }

                    frames.push({
                        transform: `translateX(-${(pageCount - 1) * pageStep}px)`,
                        offset: 1,
                    });

                    this.state.activeAnimation = carouselTrack.animate(frames, {
                        duration: animationDuration,
                        easing: 'ease-in-out',
                        fill: 'forwards',
                    });
                    return configuredDuration;
                }

                const viewport = slideEl.querySelector('.calendar-scroll-viewport');
                const track = slideEl.querySelector('.calendar-scroll-track');
                if (!viewport || !track) {
                    return configuredDuration;
                }

                track.style.transform = 'translateY(0)';

                const overflow = track.scrollHeight - viewport.clientHeight;
                if (overflow <= 24) {
                    return configuredDuration;
                }

                const animationDuration = configuredDuration;
                const pauseRatio = 0.16;
                const topPauseOffset = pauseRatio;
                const bottomPauseOffset = 1 - pauseRatio;

                this.state.activeAnimation = track.animate(
                    [
                        { transform: 'translateY(0)', offset: 0 },
                        { transform: 'translateY(0)', offset: topPauseOffset },
                        { transform: `translateY(-${overflow}px)`, offset: bottomPauseOffset },
                        { transform: `translateY(-${overflow}px)`, offset: 1 },
                    ],
                    {
                        duration: animationDuration,
                        easing: 'linear',
                        fill: 'forwards',
                    }
                );

                return configuredDuration;
            },

            /**
             * Show access pending screen
             */
            showAccessPending() {
                const player = document.getElementById('signage-player');
                player.innerHTML = `
                    <div id="access-pending">
                        <h1>Zugriff wird neu angefragt</h1>
                        <p>Dieses Geraet wurde von diesem Monitor getrennt und wird zur Landing Page zurueckgeleitet.</p>
                        <div class="device-id">
                            <strong>Device ID:</strong><br>
                            ${this.state.uuid}
                        </div>
                    </div>
                `;
                this.redirectToOnboarding();
            },

            /**@abstract
             * Show access denied screen
             */

            showAccessDenied(message) {
                const player = document.getElementById('signage-player');
                player.innerHTML = `
                    <div style="text-align: center; padding: 2rem;">
                        <h1>🚫 Access Denied</h1>
                        <p>${message || 'This device is not authorized to display content.'}</p>
                        <p style="margin-top: 1rem;">Weiterleitung zur Landing Page...</p>
                    </div>
                `;
                this.redirectToOnboarding();
            },

            /**
             * Show standby screen
             */
            showStandby(data) {
                const player = document.getElementById('signage-player');
                let content = '';
                let modeClass = '';

                if (data.standby_mode === 'custom') {
                    content = `
                        ${data.standby_image ? `<img src="${data.standby_image}" alt="Standby">` : ''}
                        ${data.standby_message ? `<p>${data.standby_message}</p>` : ''}
                    `;
                } else if (data.standby_mode === 'logo') {
                    modeClass = ' standby-logo-mode';
                    content = `<img src="${this.config.standbyLogoUrl}" alt="MachMit Haus Logo">`;
                }

                player.innerHTML = `<div id="standby-screen" class="${modeClass.trim()}">${content}</div>`;
            },

            /**
             * Show error
             */
            showWaiting() {
                const player = document.getElementById('signage-player');
                player.innerHTML = `
                    <div style="text-align: center; padding: 2rem;">
                        <h1>Verbindung wird hergestellt …</h1>
                        <p>Der Bildschirm startet, sobald der Server erreichbar ist.</p>
                    </div>
                `;
            },

            showError(message) {
                const player = document.getElementById('signage-player');
                player.innerHTML = `
                    <div style="text-align: center; padding: 2rem;">
                        <h1>⚠️ Error</h1>
                        <p>${message}</p>
                    </div>
                `;
            },

            /**
             * Show loading indicator
             */
            showLoading(show) {
                const indicator = document.getElementById('loading-indicator');
                indicator.classList.toggle('visible', show);
            },
        };

        // Initialize on page load
        document.addEventListener('DOMContentLoaded', () => {
            SignagePlayer.init();

            // text sizes depend on the screen and on the loaded web fonts
            window.addEventListener('resize', () => SignagePlayer.fitSlides());
            document.fonts?.addEventListener?.('loadingdone', () => SignagePlayer.fitSlides());
        });
    </script>
</body>
</html>

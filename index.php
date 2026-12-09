<?php

/**
 * GS MachMit!Haus Signage Plugin
 *
 * Digital signage system with screen management, content channels,
 * and whitelist-based access control.
 *
 * @version 1.0.0
 * @author stuffdev.de
 */

use Kirby\Cms\App as Kirby;
use Kirby\Http\Response as Response;
use Kirby\Toolkit\Tpl;

// Load plugin classes
require_once __DIR__ . '/classes/DurationCalculator.php';
require_once __DIR__ . '/classes/ICalParser.php';
require_once __DIR__ . '/classes/RecurrenceRule.php';
require_once __DIR__ . '/classes/SlideLibrary.php';
require_once __DIR__ . '/classes/SlideLook.php';
require_once __DIR__ . '/classes/TemplateFigures.php';
require_once __DIR__ . '/classes/AccessController.php';
require_once __DIR__ . '/classes/ChristmasTree.php';
require_once __DIR__ . '/classes/HoroscopeSlide.php';
require_once __DIR__ . '/classes/ChannelSchedule.php';
require_once __DIR__ . '/classes/ICalCache.php';
require_once __DIR__ . '/classes/PlayerSync.php';

Kirby::plugin('gs-mmh/gs-mmh-signage-plugin', [
    'options' => [
        // daily Goslarer Horoskope (HoroscopeSlide)
        'cache.horoscope' => true,
        'horoscope.url' => HoroscopeSlide::DEFAULT_URL,
        // external iCal feeds (ICalCache) and player connection state (PlayerSync)
        'cache.ical' => true,
        'cache.devices' => true,
    ],

    /**
     * Custom Panel Fields
     */
    'fields' => [
        'pending_requests' => require __DIR__ . '/fields/pending_requests/index.php',
        'onboarding_requests' => require __DIR__ . '/fields/onboarding_requests/index.php',
        'signage_preview' => require __DIR__ . '/fields/signage_preview/index.php',
        'slide_migration' => require __DIR__ . '/fields/slide_migration/index.php',
        'signage_slides' => require __DIR__ . '/fields/signage_slides/index.php',
    ],

    /**
     * Panel Area Registration
     * Adds "Signage" menu item to panel sidebar
     */
    'areas' => [
        'signage' => function ($kirby) {
            return [
                'label' => 'Signage',
                'icon' => 'display',
                'menu' => true,
                'link' => 'signage',
                'views' => [
                    [
                        'pattern' => 'signage',
                        'action' => function () {
                            return page('signage')->panel()->view();
                        },
                    ],
                    [
                        'pattern' => 'signage/screens',
                        'action' => function () use ($kirby) {
                            return page('signage/screens')->panel()->view();
                        },
                    ],
                    [
                        'pattern' => 'signage/slides',
                        'action' => function () use ($kirby) {
                            return page('signage/slides')->panel()->view();
                        },
                    ],
                    [
                        'pattern' => 'signage/channels',
                        'action' => function () use ($kirby) {
                            return page('signage/channels')->panel()->view();
                        },
                    ],
                ],
            ];
        },
    ],

    /**
     * Page Blueprints
     */
    'blueprints' => [
        'pages/signage' => __DIR__ . '/blueprints/pages/signage.yml',
        'pages/screens' => __DIR__ . '/blueprints/pages/screens.yml',
        'pages/channels' => __DIR__ . '/blueprints/pages/channels.yml',
        'pages/screen' => __DIR__ . '/blueprints/pages/screen.yml',
        'pages/channel' => __DIR__ . '/blueprints/pages/channel.yml',
        'pages/slides' => __DIR__ . '/blueprints/pages/slides.yml',
        'pages/slide' => __DIR__ . '/blueprints/pages/slide.yml',
        'pages/signage-greeting' => __DIR__ . '/blueprints/pages/signage-greeting.yml',
    ],

    /**
     * Templates
     */
    'templates' => [
        'screen' => __DIR__ . '/templates/screen.php',
        'signage-onboarding' => __DIR__ . '/templates/onboarding.php',
    ],

    /**
     * API Routes
     */
    'api' => [
        'routes' => function ($kirby) {
            return [
                [
                    'pattern' => 'signage/onboarding/request',
                    'method' => 'POST',
                    'auth' => false,
                    'action' => function () use ($kirby) {
                        $data = $kirby->request()->body()->toArray();
                        $uuid = $data['uuid'] ?? null;
                        $backend = $data['backend'] ?? null;
                        $url = $data['url'] ?? null;
                        $ip = $kirby->visitor()->ip();

                        if (!$uuid) {
                            return [
                                'status' => 'error',
                                'access' => 'denied',
                                'message' => 'Missing uuid parameter',
                            ];
                        }

                        return AccessController::registerOnboardingRequest($uuid, $ip, $backend, $url);
                    },
                ],
                [
                    'pattern' => 'signage/onboarding-status/(:any)',
                    'method' => 'GET',
                    'auth' => false,
                    'action' => function (string $uuid) {
                        return AccessController::getOnboardingStatus($uuid);
                    },
                ],
                [
                    'pattern' => 'signage/check-access',
                    'method' => 'POST',
                    'auth' => false, // Allow unauthenticated access
                    'action' => function () use ($kirby) {
                        // Read JSON body
                        $data = $kirby->request()->body()->toArray();
                        $screenSlug = $data['screen'] ?? null;
                        $uuid = $data['uuid'] ?? null;
                        $ip = $kirby->visitor()->ip();

                        if (!$screenSlug || !$uuid) {
                            return [
                                'status' => 'error',
                                'access' => 'denied',
                                'message' => 'Missing screen or uuid parameter',
                            ];
                        }

                        $result = AccessController::checkAccess($screenSlug, $uuid, $ip);

                        // One request per heartbeat: an approved player gets the
                        // content revision right away (no extra content-state call).
                        if (($result['access'] ?? null) === 'granted') {
                            $screen = $kirby->page('signage/screens/' . $screenSlug);
                            if ($screen) {
                                $result['revision'] = AccessController::getContentState($screen)['revision'];
                            }
                            $offline = $data['offline_seconds'] ?? null;
                            PlayerSync::touch($screenSlug, $uuid, is_numeric($offline) ? (int) $offline : null);
                        }

                        return $result;
                    },
                ],
                [
                    'pattern' => 'signage/content/(:any)',
                    'method' => 'GET',
                    'auth' => false, // Allow unauthenticated access
                    'action' => function (string $screenSlug) use ($kirby) {
                        $screen = $kirby->page('signage/screens/' . $screenSlug);

                        if (!$screen) {
                            return [
                                'code' => 404,
                                'status' => 'error',
                                'message' => 'Screen not found',
                            ];
                        }

                        // The revision is the ETag: an unchanged state is answered
                        // with 304 and the player keeps its copy.
                        $preview = AccessController::previewOptions($kirby);
                        $revision = AccessController::getContentState($screen, $preview)['revision'];
                        $headers = [
                            'ETag' => PlayerSync::etag($revision),
                            'Cache-Control' => 'no-cache',
                        ];

                        if (PlayerSync::etagMatches($kirby->request()->header('If-None-Match'), $revision)) {
                            return new Response('', 'application/json', 304, $headers);
                        }

                        return Response::json(AccessController::getContentData($screen, $preview), 200, null, $headers);
                    },
                ],
                [
                    'pattern' => 'signage/content-state/(:any)',
                    'method' => 'GET',
                    'auth' => false,
                    'action' => function (string $screenSlug) use ($kirby) {
                        $screen = $kirby->page('signage/screens/' . $screenSlug);

                        if (!$screen) {
                            return [
                                'code' => 404,
                                'status' => 'error',
                                'message' => 'Screen not found',
                            ];
                        }

                        $preview = AccessController::previewOptions($kirby);
                        if ($preview === []) {
                            $offline = $kirby->request()->get('offline');
                            PlayerSync::touch(
                                $screenSlug,
                                $kirby->request()->get('device'),
                                is_numeric($offline) ? (int) $offline : null,
                            );
                        }

                        return AccessController::getContentState($screen, $preview);
                    },
                ],
                [
                    'pattern' => 'signage/migrate-slides',
                    'method' => 'POST',
                    'auth' => true,
                    'action' => function () use ($kirby) {
                        $user = $kirby->user();
                        if (!$user || !$user->isAdmin()) {
                            return ['code' => 403, 'status' => 'error', 'message' => 'Nur Administratoren dürfen die Migration ausführen.'];
                        }

                        try {
                            $result = SlideLibrary::migrate();
                        } catch (Throwable $e) {
                            return ['code' => 500, 'status' => 'error', 'message' => $e->getMessage()];
                        }

                        return ['status' => 'success'] + $result;
                    },
                ],
                [
                    'pattern' => 'signage/approve-onboarding-request',
                    'method' => 'POST',
                    'auth' => true,
                    'action' => function () use ($kirby) {
                        $uuid = $kirby->request()->get('uuid');
                        $screenSlug = $kirby->request()->get('screen');
                        $label = $kirby->request()->get('label', 'Unknown Device');

                        return AccessController::approveOnboardingRequest($uuid, $screenSlug, $label);
                    },
                ],
                [
                    'pattern' => 'signage/deny-onboarding-request',
                    'method' => 'POST',
                    'auth' => true,
                    'action' => function () use ($kirby) {
                        $uuid = $kirby->request()->get('uuid');

                        return AccessController::denyOnboardingRequest($uuid);
                    },
                ],
                [
                    'pattern' => 'signage/remove-denied-onboarding-request',
                    'method' => 'POST',
                    'auth' => true,
                    'action' => function () use ($kirby) {
                        $uuid = $kirby->request()->get('uuid');

                        return AccessController::removeDeniedOnboardingRequest($uuid);
                    },
                ],
                [
                    'pattern' => 'signage/approve-request',
                    'method' => 'POST',
                    'auth' => true, // Requires panel login
                    'action' => function () use ($kirby) {
                        $screenSlug = $kirby->request()->get('screen');
                        $uuid = $kirby->request()->get('uuid');
                        $label = $kirby->request()->get('label', 'Unknown Device');

                        return AccessController::approveRequest($screenSlug, $uuid, $label);
                    },
                ],
                [
                    'pattern' => 'signage/reassign-approved-device',
                    'method' => 'POST',
                    'auth' => true,
                    'action' => function () use ($kirby) {
                        $fromScreenSlug = $kirby->request()->get('fromScreen');
                        $toScreenSlug = $kirby->request()->get('toScreen');
                        $uuid = $kirby->request()->get('uuid');

                        return AccessController::reassignApprovedDevice($fromScreenSlug, $toScreenSlug, $uuid);
                    },
                ],
                [
                    'pattern' => 'signage/revoke-approved-device',
                    'method' => 'POST',
                    'auth' => true,
                    'action' => function () use ($kirby) {
                        $screenSlug = $kirby->request()->get('screen');
                        $uuid = $kirby->request()->get('uuid');

                        return AccessController::revokeApprovedDevice($screenSlug, $uuid);
                    },
                ],
                [
                    'pattern' => 'signage/rename-approved-device',
                    'method' => 'POST',
                    'auth' => true,
                    'action' => function () use ($kirby) {
                        $screenSlug = $kirby->request()->get('screen');
                        $uuid = $kirby->request()->get('uuid');
                        $label = $kirby->request()->get('label', '');

                        return AccessController::renameApprovedDevice($screenSlug, $uuid, $label);
                    },
                ],
                [
                    'pattern' => 'signage/deny-request',
                    'method' => 'POST',
                    'auth' => true, // Requires panel login
                    'action' => function () use ($kirby) {
                        $screenSlug = $kirby->request()->get('screen');
                        $uuid = $kirby->request()->get('uuid');

                        return AccessController::denyRequest($screenSlug, $uuid);
                    },
                ],
                [
                    'pattern' => 'signage/remove-denied',
                    'method' => 'POST',
                    'auth' => true, // Requires panel login
                    'action' => function () use ($kirby) {
                        $screenSlug = $kirby->request()->get('screen');
                        $uuid = $kirby->request()->get('uuid');

                        if (!$screenSlug || !$uuid) {
                            return [
                                'status' => 'error',
                                'message' => 'Missing screen or uuid parameter',
                            ];
                        }

                        $screen = $kirby->page('signage/screens/' . $screenSlug);
                        if (!$screen) {
                            return [
                                'status' => 'error',
                                'message' => 'Screen not found',
                            ];
                        }

                        $deniedArray = [];
                        foreach ($screen->denied_requests()->toStructure() as $entry) {
                            if ($entry->uuid()->value() !== $uuid) {
                                $deniedArray[] = [
                                    'uuid' => $entry->uuid()->value(),
                                    'ip' => $entry->ip()->value(),
                                    'user_agent' => $entry->user_agent()->value(),
                                    'denied_at' => $entry->denied_at()->value(),
                                ];
                            }
                        }

                        $screen->update([
                            'denied_requests' => \Kirby\Data\Yaml::encode($deniedArray),
                        ]);

                        return [
                            'status' => 'success',
                            'message' => 'Denied entry removed',
                        ];
                    },
                ],
            ];
        },
    ],

    /**
     * Page Methods
     * Custom methods available on page objects
     */
    'pageMethods' => [
        'calculatedDuration' => function () {
            if ($this->intendedTemplate()->name() === 'slide') {
                return DurationCalculator::calculate($this);
            }

            return 0;
        },
        'durationCalculationDetails' => function () {
            if ($this->intendedTemplate()->name() === 'slide') {
                return DurationCalculator::getCalculationDetails($this);
            }

            return '';
        },
        'channelSlides' => function () {
            if ($this->intendedTemplate()->name() !== 'channel') {
                return new \Kirby\Cms\Pages([]);
            }

            return SlideLibrary::slidesOf($this);
        },
        'slideCount' => function () {
            return $this->channelSlides()->count();
        },
        'slidesTotalDuration' => function () {
            // what the player runs: active slides with this channel's durations
            return array_sum(SlideLibrary::activeSlidesOf($this)->toArray(
                fn ($slide) => DurationCalculator::forChannel($slide, $this),
            ));
        },
        'slidesDurationSummary' => function () {
            if ($this->intendedTemplate()->name() !== 'channel') {
                return '';
            }

            $lines = [];
            foreach ($this->channelSlides() as $slide) {
                $set = SlideLibrary::durationIn($this, $slide);
                $legacy = DurationCalculator::legacyDuration($slide);
                $duration = DurationCalculator::forChannel($slide, $this);
                $source = match (true) {
                    $set !== null => '',
                    $legacy !== null => ' (alte Folien-Einstellung)',
                    default => ' (automatisch)',
                };
                $lines[] = '- ' . $slide->title()->value() . ': ' . $duration . ' Sek.' . $source
                    . ' · ' . $slide->statusLabel();
            }

            return $lines === [] ? '' : implode("\n", $lines);
        },
        'legacyDurationInfo' => function () {
            $legacy = DurationCalculator::legacyDuration($this);

            return $legacy === null
                ? ''
                : 'Früher an der Folie festgelegt: ' . $legacy . ' Sek. – gilt weiter, bis der Kanal eine eigene Dauer setzt.';
        },
        'optionLabel' => function (string $field) {
            // label of a select value from the blueprint ("Überblenden" instead of "fade")
            $value = (string) $this->content()->get($field)->value();
            $definition = $this->blueprint()->field($field) ?? [];
            $value = $value !== '' ? $value : (string) ($definition['default'] ?? '');

            foreach ((array) ($definition['options'] ?? []) as $key => $option) {
                $optionValue = is_array($option) ? (string) ($option['value'] ?? '') : (string) $key;
                if ($optionValue === $value) {
                    $text = is_array($option) ? ($option['text'] ?? $value) : $option;

                    return is_array($text) ? (string) (reset($text) ?: $value) : (string) $text;
                }
            }

            return $value;
        },
        'statusLabel' => function () {
            // the label from the blueprint ("Aktiv"), not the raw status ("unlisted")
            $status = $this->status();
            $options = $this->blueprint()->status();
            $label = $options[$status]['label'] ?? $status;

            return is_array($label) ? (string) (reset($label) ?: $status) : (string) $label;
        },
        'usedInChannels' => function () {
            if ($this->intendedTemplate()->name() !== 'slide') {
                return new \Kirby\Cms\Pages([]);
            }

            return SlideLibrary::channelsUsing($this);
        },
        'usageInfo' => function () {
            $channels = $this->usedInChannels();

            if ($channels->count() === 0) {
                return 'Keinem Kanal zugeordnet – kann gelöscht werden.';
            }

            $slide = $this;
            $titles = implode(', ', array_map(function ($c) use ($slide) {
                $seconds = DurationCalculator::forChannel($slide, $c);

                return $c->title()->value() . ' (' . $seconds . ' Sek.)';
            }, $channels->values()));

            return $channels->count() === 1
                ? 'Verwendet in: ' . $titles . ' – kann gelöscht werden (wird dort entfernt).'
                : 'Verwendet in ' . $channels->count() . ' Kanälen: ' . $titles . ' – Löschen erst möglich, wenn nur noch ein Kanal übrig ist.';
        },
        // Panel: when the players of this screen were last connected
        'playerStatusInfo' => function () {
            if ($this->intendedTemplate()->name() !== 'screen') {
                return '';
            }

            $labels = [];
            foreach ($this->whitelist()->toStructure() as $entry) {
                $labels[(string) $entry->uuid()->value()] = (string) $entry->label()->value();
            }

            return PlayerSync::statusText($this->slug(), array_filter($labels));
        },
        'isActiveNow' => function () {
            if ($this->intendedTemplate()->name() !== 'screen') {
                return false;
            }

            return ChannelSchedule::isWithinActiveTimes(
                $this->active_times()->yaml(),
                ChannelSchedule::now(),
            );
        },
        // Base channel the screen plays right now (first matching "replace"
        // schedule entry, otherwise the primary channel).
        'activeChannel' => function () {
            if ($this->intendedTemplate()->name() !== 'screen') {
                return null;
            }

            return ChannelSchedule::resolve($this)[0] ?? null;
        },
        // All channels played right now: base channel plus every matching
        // "add" schedule entry.
        'activeChannels' => function () {
            if ($this->intendedTemplate()->name() !== 'screen') {
                return [];
            }

            return ChannelSchedule::resolve($this);
        },
    ],

    /**
     * Hooks
     */
    'hooks' => [
        // DreamForm action for the christmas tree (greetings → moderation → tree).
        // DreamForm is optional: the signage plugin works without it.
        'system.loadPlugins:after' => function () {
            if (class_exists(\tobimori\DreamForm\DreamForm::class)) {
                require_once __DIR__ . '/classes/ChristmasTreeAction.php';
                \tobimori\DreamForm\DreamForm::register(ChristmasTreeAction::class);
            }
        },
        'page.delete:before' => function ($page) {
            if ($page->intendedTemplate()->name() === 'slide') {
                SlideLibrary::guardDelete($page);
            }
            if ($page->intendedTemplate()->name() === 'screen') {
                try {
                    AccessController::moveScreenDevicesToPendingForScreen($page);
                } catch (Throwable $e) {
                    error_log('Signage: Failed to move devices before screen deletion - ' . $e->getMessage());
                }
            }
        },
        'page.delete:after' => function ($status, $page) {
            if ($page->intendedTemplate()->name() === 'slide') {
                SlideLibrary::afterDelete($page);
            }
        },
    ],

    /**
     * Routes
     * Frontend routes for screen display and plugin assets
     */
    'routes' => [
        [
            'pattern' => 'signage',
            'action' => function () {
                $page = page('signage');
                if (!$page) {
                    return page('error');
                }

                return new Response(
                    Tpl::load(__DIR__ . '/templates/onboarding.php', ['page' => $page]),
                    'text/html',
                );
            },
        ],
        [
            'pattern' => 'signage/assets/css/(:any)',
            'action' => function ($file) {
                $path = __DIR__ . '/assets/css/' . $file;
                if (file_exists($path)) {
                    return new Response(file_get_contents($path), 'text/css');
                }

                return false;
            },
        ],
        [
            // Service worker of the player. Served below /signage, but allowed
            // to control the whole origin (media files live under /media).
            'pattern' => 'signage/sw.js',
            'action' => function () {
                return new Response(
                    file_get_contents(__DIR__ . '/assets/js/signage-sw.js'),
                    'application/javascript',
                    200,
                    ['Service-Worker-Allowed' => '/', 'Cache-Control' => 'no-cache'],
                );
            },
        ],
        [
            'pattern' => 'signage/assets/js/(:any)',
            'action' => function ($file) {
                $path = __DIR__ . '/assets/js/' . basename($file);
                if (is_file($path) && str_ends_with($path, '.js')) {
                    return new Response(
                        file_get_contents($path),
                        'application/javascript',
                        200,
                        ['Cache-Control' => 'no-cache'],
                    );
                }

                return false;
            },
        ],
        [
            'pattern' => 'signage/(:any)',
            'action' => function ($screenSlug) {
                $screen = page('signage/screens/' . $screenSlug);
                if (!$screen) {
                    return page('error');
                }

                // Return the page itself, which will use the screen template
                return $screen;
            },
        ],
    ],

    /**
     * Translations
     */
    'translations' => [
        'en' => [
            // Signage Area
            'signage.area.label' => 'Signage',
            'signage.screens.title' => 'Signage Screens',
            'signage.channels.title' => 'Content Channels',

            // Screen Blueprint
            'signage.screen.title' => 'Screen Configuration',
            'signage.screen.tab.settings' => 'Settings',
            'signage.screen.tab.content' => 'Content',
            'signage.screen.tab.access' => 'Access Control',
            'signage.screen.tab.schedule' => 'Schedule',
            'signage.screen.field.screen_id' => 'Screen ID',
            'signage.screen.field.screen_id.help' => 'Unique identifier for this screen (used in URLs)',
            'signage.screen.field.orientation' => 'Orientation',
            'signage.screen.field.orientation.horizontal' => 'Horizontal (Landscape)',
            'signage.screen.field.orientation.vertical' => 'Vertical (Portrait)',
            'signage.screen.field.assigned_channel' => 'Primary Channel',
            'signage.screen.field.assigned_channel.help' => 'Default channel when no schedule matches',
            'signage.screen.field.active_times' => 'Active Hours',
            'signage.screen.field.active_times.help' => 'Screen displays content during these hours',
            'signage.screen.field.whitelist_enabled' => 'Enable Access Control',
            'signage.screen.field.whitelist_enabled.help' => 'Require device approval before displaying content',
            'signage.screen.field.whitelist' => 'Approved Devices',
            'signage.screen.field.pending_requests' => 'Pending Access Requests',
            'signage.screen.field.standby_mode' => 'Standby Mode',
            'signage.screen.field.standby_image' => 'Standby Image',
            'signage.screen.field.standby_message' => 'Standby Message',
            'signage.screen.field.channel_schedule' => 'Time-Based Channel Schedule',

            // Channel Blueprint
            'signage.channel.title' => 'Content Channel',
            'signage.channel.field.channel_id' => 'Channel ID',
            'signage.channel.field.description' => 'Description',
            'signage.channel.field.background_color' => 'Background Color',
            'signage.channel.field.default_bg_image' => 'Default Background Image',
            'signage.channel.field.default_bg_video' => 'Default Background Video',
            'signage.channel.field.default_overlay_color' => 'Default Overlay Color',
            'signage.channel.field.default_overlay_opacity' => 'Default Overlay Opacity',

            // Slide Blueprint
            'signage.slide.title' => 'Content Slide',
            'signage.slide.tab.content' => 'Content',
            'signage.slide.tab.background' => 'Background',
            'signage.slide.tab.preview' => 'Preview',
            'signage.slide.field.slide_type' => 'Slide Type',
            'signage.slide.field.slide_type.video' => 'Full-Screen Video',
            'signage.slide.field.slide_type.calendar' => 'Calendar / Events',
            'signage.slide.field.transition' => 'Transition Effect',
            'signage.slide.field.transition.fade' => 'Fade',
            'signage.slide.field.transition.slide' => 'Slide',
            'signage.slide.field.transition.zoom' => 'Zoom',
            'signage.slide.field.transition.none' => 'None (Instant)',
            'signage.slide.field.bg_type' => 'Background Type',
            'signage.slide.field.bg_type.none' => 'Use Channel Default',
            'signage.slide.field.bg_type.image' => 'Custom Image',
            'signage.slide.field.bg_type.video' => 'Custom Video (Looping)',
            'signage.slide.field.bg_type.color' => 'Solid Color Only',
            'signage.slide.field.overlay_enabled' => 'Enable Overlay',
            'signage.slide.field.overlay_color' => 'Overlay Color',
            'signage.slide.field.overlay_opacity' => 'Opacity',

            // Calendar
            'signage.slide.field.calendar_source_type' => 'Calendar Source',
            'signage.slide.field.calendar_source_type.external' => 'External iCal URL',
            'signage.slide.field.calendar_source_type.pages' => 'Kirby Pages',
            'signage.slide.field.calendar_source' => 'iCal URL',
            'signage.slide.field.calendar_layout' => 'Display Layout',
            'signage.slide.field.calendar_layout.list' => 'Event List',
            'signage.slide.field.calendar_layout.agenda' => 'Agenda View',
            'signage.slide.field.calendar_layout.grid' => 'Grid View',
            'signage.slide.field.calendar_range' => 'Date Range',
            'signage.slide.field.calendar_range.today' => 'Today Only',
            'signage.slide.field.calendar_range.week' => 'This Week',
            'signage.slide.field.calendar_range.month' => 'This Month',
            'signage.slide.field.calendar_max_events' => 'Max Events',

        ],

        'de' => [
            // Signage Bereich
            'signage.area.label' => 'Beschilderung',
            'signage.screens.title' => 'Bildschirme',
            'signage.channels.title' => 'Inhaltskanäle',

            // Bildschirm Blueprint
            'signage.screen.title' => 'Bildschirm-Konfiguration',
            'signage.screen.tab.settings' => 'Einstellungen',
            'signage.screen.tab.content' => 'Inhalt',
            'signage.screen.tab.access' => 'Zugriffskontrolle',
            'signage.screen.tab.schedule' => 'Zeitplan',
            'signage.screen.field.screen_id' => 'Bildschirm-ID',
            'signage.screen.field.screen_id.help' => 'Eindeutige Kennung für diesen Bildschirm (wird in URLs verwendet)',
            'signage.screen.field.orientation' => 'Ausrichtung',
            'signage.screen.field.orientation.horizontal' => 'Horizontal (Querformat)',
            'signage.screen.field.orientation.vertical' => 'Vertikal (Hochformat)',
            'signage.screen.field.assigned_channel' => 'Primärer Kanal',
            'signage.screen.field.assigned_channel.help' => 'Standardkanal wenn kein Zeitplan passt',
            'signage.screen.field.active_times' => 'Aktive Zeiten',
            'signage.screen.field.active_times.help' => 'Bildschirm zeigt Inhalte während dieser Zeiten',
            'signage.screen.field.whitelist_enabled' => 'Zugriffskontrolle aktivieren',
            'signage.screen.field.whitelist_enabled.help' => 'Gerätegenehmigung vor Anzeige von Inhalten erforderlich',
            'signage.screen.field.whitelist' => 'Genehmigte Geräte',
            'signage.screen.field.pending_requests' => 'Ausstehende Zugriffsanfragen',
            'signage.screen.field.standby_mode' => 'Standby-Modus',
            'signage.screen.field.standby_image' => 'Standby-Bild',
            'signage.screen.field.standby_message' => 'Standby-Nachricht',
            'signage.screen.field.channel_schedule' => 'Zeitbasierter Kanalplan',

            // Kanal Blueprint
            'signage.channel.title' => 'Inhaltskanal',
            'signage.channel.field.channel_id' => 'Kanal-ID',
            'signage.channel.field.description' => 'Beschreibung',
            'signage.channel.field.background_color' => 'Hintergrundfarbe',
            'signage.channel.field.default_bg_image' => 'Standard-Hintergrundbild',
            'signage.channel.field.default_bg_video' => 'Standard-Hintergrundvideo',
            'signage.channel.field.default_overlay_color' => 'Standard-Overlay-Farbe',
            'signage.channel.field.default_overlay_opacity' => 'Standard-Overlay-Deckkraft',

            // Folie Blueprint
            'signage.slide.title' => 'Inhaltsfolie',
            'signage.slide.tab.content' => 'Inhalt',
            'signage.slide.tab.background' => 'Hintergrund',
            'signage.slide.tab.preview' => 'Vorschau',
            'signage.slide.field.slide_type' => 'Folientyp',
            'signage.slide.field.slide_type.video' => 'Vollbild-Video',
            'signage.slide.field.slide_type.calendar' => 'Kalender / Termine',
            'signage.slide.field.transition' => 'Übergangseffekt',
            'signage.slide.field.transition.fade' => 'Überblenden',
            'signage.slide.field.transition.slide' => 'Schieben',
            'signage.slide.field.transition.zoom' => 'Zoom',
            'signage.slide.field.transition.none' => 'Ohne (Sofort)',
            'signage.slide.field.bg_type' => 'Hintergrundtyp',
            'signage.slide.field.bg_type.none' => 'Kanal-Standard verwenden',
            'signage.slide.field.bg_type.image' => 'Eigenes Bild',
            'signage.slide.field.bg_type.video' => 'Eigenes Video (Endlosschleife)',
            'signage.slide.field.bg_type.color' => 'Nur Volltonfarbe',
            'signage.slide.field.overlay_enabled' => 'Overlay aktivieren',
            'signage.slide.field.overlay_color' => 'Overlay-Farbe',
            'signage.slide.field.overlay_opacity' => 'Deckkraft',

            // Kalender
            'signage.slide.field.calendar_source_type' => 'Kalenderquelle',
            'signage.slide.field.calendar_source_type.external' => 'Externe iCal-URL',
            'signage.slide.field.calendar_source_type.pages' => 'Kirby-Seiten',
            'signage.slide.field.calendar_source' => 'iCal-URL',
            'signage.slide.field.calendar_layout' => 'Anzeigeformat',
            'signage.slide.field.calendar_layout.list' => 'Terminliste',
            'signage.slide.field.calendar_layout.agenda' => 'Agenda-Ansicht',
            'signage.slide.field.calendar_layout.grid' => 'Rasteransicht',
            'signage.slide.field.calendar_range' => 'Zeitraum',
            'signage.slide.field.calendar_range.today' => 'Nur heute',
            'signage.slide.field.calendar_range.week' => 'Diese Woche',
            'signage.slide.field.calendar_range.month' => 'Dieser Monat',
            'signage.slide.field.calendar_max_events' => 'Max. Termine',

            // Blöcke
        ],
    ],
]);

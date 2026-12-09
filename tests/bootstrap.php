<?php

/**
 * PHPUnit bootstrap.
 *
 * Boots a minimal Kirby instance in a temp directory, so tests need neither
 * the real content nor the host site (no DB, no network).
 */

require __DIR__ . '/../vendor/autoload.php';

$tmp = sys_get_temp_dir() . '/gs-mmh-signage-plugin-phpunit';

new Kirby\Cms\App([
    'roots' => [
        'index' => $tmp,
        'base' => $tmp,
        'site' => $tmp . '/site',
        'content' => $tmp . '/content',
        'cache' => $tmp . '/cache',
        'sessions' => $tmp . '/sessions',
        'accounts' => $tmp . '/accounts',
        'logs' => $tmp . '/logs',
    ],
    'urls' => [
        'index' => 'https://mmh.test',
    ],
]);

require_once dirname(__DIR__) . '/classes/DurationCalculator.php';
require_once dirname(__DIR__) . '/classes/ICalParser.php';
require_once dirname(__DIR__) . '/classes/RecurrenceRule.php';
require_once dirname(__DIR__) . '/classes/ChristmasTree.php';
require_once dirname(__DIR__) . '/classes/HoroscopeSlide.php';
require_once dirname(__DIR__) . '/classes/ChannelSchedule.php';
require_once dirname(__DIR__) . '/classes/SlideLibrary.php';
require_once dirname(__DIR__) . '/classes/SlideLook.php';
require_once dirname(__DIR__) . '/classes/TemplateFigures.php';
require_once dirname(__DIR__) . '/classes/LookMigration.php';
require_once dirname(__DIR__) . '/classes/AccessController.php';
require_once dirname(__DIR__) . '/classes/ICalCache.php';
require_once dirname(__DIR__) . '/classes/PlayerSync.php';

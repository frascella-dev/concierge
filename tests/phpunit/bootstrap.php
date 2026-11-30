<?php
/**
 * PHPUnit bootstrap: the WordPress test suite (wp-phpunit), with Concierge loaded as a
 * must-use plugin. Run through bin/test, which starts it inside the dev Docker.
 */

declare(strict_types=1);

$concierge_root = dirname(__DIR__, 2);
require_once $concierge_root . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

putenv('WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php');
$concierge_tests = getenv('WP_TESTS_DIR') ?: $concierge_root . '/vendor/wp-phpunit/wp-phpunit';
require_once $concierge_tests . '/includes/functions.php';

tests_add_filter('muplugins_loaded', static function () use ($concierge_root): void {
    require $concierge_root . '/concierge.php';
    Concierge\Install\Installer::migrate();
});

require $concierge_tests . '/includes/bootstrap.php';
require_once __DIR__ . '/TestCase.php';

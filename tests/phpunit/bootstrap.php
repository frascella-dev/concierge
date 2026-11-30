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

// Integration tests load the plugins they cover: CONCIERGE_TEST_PLUGINS (see bin/test-integrations).
$concierge_plugins = array_filter(explode(',', (string) getenv('CONCIERGE_TEST_PLUGINS')));

tests_add_filter('muplugins_loaded', static function () use ($concierge_root, $concierge_plugins): void {
    require $concierge_root . '/concierge.php';
    Concierge\Install\Installer::migrate();
    foreach ($concierge_plugins as $plugin) {
        $file = WP_PLUGIN_DIR . '/' . trim($plugin);
        if (!is_readable($file)) {
            fwrite(STDERR, "Integration plugin missing: {$plugin}\n");
            continue;
        }
        require_once $file;
    }
    if (in_array('polylang/polylang.php', $concierge_plugins, true)) {
        // As Polylang's own tests: the admin model and context, so languages can be added.
        tests_add_filter('pll_model', static fn () => 'PLL_Admin_Model');
        tests_add_filter('pll_context', static fn () => 'PLL_Admin');
    }
    if (in_array('woocommerce/woocommerce.php', $concierge_plugins, true)) {
        // WooCommerce's own test bootstrap does the same: install on the test database.
        tests_add_filter('setup_theme', static function (): void {
            WC_Install::install();
            $GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            wp_roles();
        });
    }
});

require $concierge_tests . '/includes/bootstrap.php';
require_once __DIR__ . '/TestCase.php';

<?php

/**
 * Plugin Name:       Concierge
 * Plugin URI:        https://github.com/frascella-dev/concierge
 * Description:       The MCP server for WordPress. Connect Claude and ChatGPT to your site with one URL and a consent screen: they manage content, media, SEO, WooCommerce and more, as a WordPress user, within the rules you set, with every change logged and reversible.
 * Version:           0.2.0
 * Requires at least: 6.9
 * Tested up to:      7.1
 * Requires PHP:      8.1
 * Author:            Emanuele Frascella
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       concierge
 * Domain Path:       /languages
 * Update URI:        https://github.com/frascella-dev/concierge
 *
 * Every tool is a WordPress Ability (the core Abilities API, 6.9+): Concierge adds the
 * MCP transport, an OAuth 2.1 authorization server, policies, an audit log and undo.
 * The main file holds no logic: constants, the autoloader, the bootstrap.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('CONCIERGE_VERSION', '0.2.0');
define('CONCIERGE_FILE', __FILE__);
define('CONCIERGE_DIR', plugin_dir_path(__FILE__));
define('CONCIERGE_URL', plugin_dir_url(__FILE__));
define('CONCIERGE_OPTION', 'concierge_settings');

// The plugin's own classes: Concierge\Foo\Bar → includes/Foo/Bar.php. No Composer at runtime.
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Concierge\\')) {
        return;
    }
    $file = CONCIERGE_DIR . 'includes/' . str_replace('\\', '/', substr($class, 10)) . '.php';
    if (is_readable($file)) {
        require $file;
    }
});

// Action Scheduler runs the long jobs (bulk edits, batches of uploads). It negotiates its own
// version when WooCommerce or another plugin ships one too.
if (is_readable(CONCIERGE_DIR . 'lib/action-scheduler/action-scheduler.php')) {
    require_once CONCIERGE_DIR . 'lib/action-scheduler/action-scheduler.php';
}

register_activation_hook(__FILE__, [Concierge\Install\Installer::class, 'activate']);
register_deactivation_hook(__FILE__, [Concierge\Install\Installer::class, 'deactivate']);

Concierge\Plugin::boot();

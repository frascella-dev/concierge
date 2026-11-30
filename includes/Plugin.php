<?php

/**
 * Wires everything to WordPress. One line per part, each a class with its own boot().
 */

declare(strict_types=1);

namespace Concierge;

final class Plugin
{
    public static function boot(): void
    {
        add_action('plugins_loaded', [Install\Installer::class, 'maybe_migrate'], 5);
        add_action('init', [self::class, 'load_textdomain']);

        // The catalog: modules become WordPress Abilities when the registry is built.
        Abilities\Registry::boot();
        // The MCP endpoint (Streamable HTTP) and OAuth discovery.
        Mcp\Endpoint::boot();
        OAuth\Discovery::boot();
        // The authorization server: consent, tokens, registration, revocation.
        OAuth\Server::boot();

        // The maintenance page, when an AI (or a person) turns it on.
        Site\Maintenance::boot();
        // WooCommerce, SEO, Elementor, ACF, languages: content_get sections and undo.
        Integrations\Integrations::boot();
        // Undo for files written by the developer tools.
        Developer\Files::boot();

        // Housekeeping: old log rows, expired tokens, forgotten clients.
        add_action('concierge_daily', [Audit\Logger::class, 'prune']);
        add_action('concierge_daily', [OAuth\Tokens::class, 'prune']);

        // The admin app's API, and the checks behind Connect and Site Health (REST, so always).
        Admin\RestAdmin::boot();
        Admin\Diagnostics::boot();
        if (is_admin()) {
            // The Concierge screen, and "AI connections" on the profile screen.
            Admin\Admin::boot();
            Admin\Profile::boot();
        }
        if (class_exists(Updater\GitHub::class)) {
            Updater\GitHub::boot();
        }
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('concierge', Cli\Command::class);
        }

        add_action('before_woocommerce_init', static function (): void {
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', CONCIERGE_FILE, true);
            }
        });
    }

    public static function load_textdomain(): void
    {
        load_plugin_textdomain('concierge', false, dirname(plugin_basename(CONCIERGE_FILE)) . '/languages');
    }
}

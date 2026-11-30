<?php

/**
 * The admin screen (a React app in build/admin.js) and the notice on proposed changes.
 */

declare(strict_types=1);

namespace Concierge\Admin;

use Concierge\Content\Proposals;

final class Admin
{
    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('admin_notices', [self::class, 'proposal_notice']);
        add_action('admin_post_concierge_apply_proposal', [self::class, 'apply_proposal']);
        add_filter('plugin_action_links_' . plugin_basename(CONCIERGE_FILE), static function (array $links): array {
            array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=concierge')) . '">' . esc_html__('Settings', 'concierge') . '</a>');
            return $links;
        });
    }

    /** A concierge bell, as WordPress wants menu icons: an SVG it can recolour. */
    private static function icon(): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 3a1.25 1.25 0 0 0-1.25 1.25v.33A6.5 6.5 0 0 0 3.5 11v1h13v-1a6.5 6.5 0 0 0-5.25-6.42v-.33A1.25 1.25 0 0 0 10 3zM2 13.5a.5.5 0 0 0-.5.5v1a.5.5 0 0 0 .5.5h16a.5.5 0 0 0 .5-.5v-1a.5.5 0 0 0-.5-.5z"/></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public static function menu(): void
    {
        add_menu_page(
            'Concierge',
            'Concierge',
            'manage_options',
            'concierge',
            [self::class, 'render'],
            self::icon(),
            81
        );
    }

    public static function render(): void
    {
        echo '<div class="wrap concierge-wrap"><div id="concierge-admin"><p>' . esc_html__('Loading…', 'concierge') . '</p></div></div>';
    }

    public static function assets(string $hook): void
    {
        if ($hook !== 'toplevel_page_concierge') {
            return;
        }
        $asset_file = CONCIERGE_DIR . 'build/admin.asset.php';
        if (!is_readable($asset_file)) {
            return;
        }
        $asset = require $asset_file;
        wp_enqueue_script('concierge-admin', CONCIERGE_URL . 'build/admin.js', $asset['dependencies'], $asset['version'], true);
        wp_set_script_translations('concierge-admin', 'concierge', CONCIERGE_DIR . 'languages');
        wp_add_inline_script('concierge-admin', 'window.conciergeAdmin = ' . wp_json_encode([
            'restRoot' => esc_url_raw(rest_url()),
            'nonce' => wp_create_nonce('wp_rest'),
        ]) . ';', 'before');
        wp_enqueue_style('wp-components');
        if (is_readable(CONCIERGE_DIR . 'build/admin.css')) {
            wp_enqueue_style('concierge-admin', CONCIERGE_URL . 'build/admin.css', ['wp-components'], $asset['version']);
        }
    }

    /** On a proposal's edit screen: what it is, and how to apply it. */
    public static function proposal_notice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->base !== 'post' || empty($_GET['post'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which post is open
            return;
        }
        $id = absint($_GET['post']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $original = (int) get_post_meta($id, Proposals::META, true);
        if (!$original || !current_user_can('edit_post', $original)) {
            return;
        }
        $apply = wp_nonce_url(admin_url('admin-post.php?action=concierge_apply_proposal&proposal=' . $id), 'concierge_apply_' . $id);
        printf(
            '<div class="notice notice-info"><p>%s <a href="%s">%s</a> · <a class="button button-primary" href="%s">%s</a></p></div>',
            esc_html__('This draft holds changes an AI proposed for a published page. Review it, then apply it to the original.', 'concierge'),
            esc_url((string) get_edit_post_link($original)),
            esc_html(get_the_title($original)),
            esc_url($apply),
            esc_html__('Apply to the published page', 'concierge')
        );
    }

    public static function apply_proposal(): void
    {
        $id = isset($_GET['proposal']) ? absint($_GET['proposal']) : 0;
        check_admin_referer('concierge_apply_' . $id);
        \Concierge\Audit\ChangeSet::begin();
        $result = Proposals::apply($id);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()));
        }
        \Concierge\Audit\ChangeSet::commit(0);
        wp_safe_redirect((string) get_edit_post_link((int) $result['post'], 'raw'));
        exit;
    }
}

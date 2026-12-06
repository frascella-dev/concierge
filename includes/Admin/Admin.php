<?php

/**
 * The admin screen (a React app in build/admin.js) and the notice on proposed changes.
 */

declare(strict_types=1);

namespace Concierge\Admin;

use Concierge\Content\Proposals;

final class Admin
{
    /**
     * The dashboard, laid out like Chiaro, Agenda and Postino: each item is a WordPress page
     * holding the same React app (`build/admin.js`, source in `src/`), told which view to show
     * by `data-view`.
     *
     *   Concierge
     *     Overview     AI access, connections, this week's calls, what happened last
     *     Connect      the address to paste, client by client, and whether the site is ready
     *     Connections  every app and token, by whom, with what
     *     Tools        modules and tools on or off, how they are offered, a runner
     *     Activity     the log, with undo, and the changes waiting for review
     *     Rules        the site brief, content, people and limits, network, sign-in
     *     Settings     the log, abilities, data, the wp-config switches
     *
     * @return array<string,array{0:string,1:string}> page slug => [view, label]
     */
    public static function views(): array
    {
        return [
            'concierge' => ['overview', __('Overview', 'concierge')],
            'concierge-connect' => ['connect', __('Connect', 'concierge')],
            'concierge-connections' => ['connections', __('Connections', 'concierge')],
            'concierge-tools' => ['tools', __('Tools', 'concierge')],
            'concierge-activity' => ['activity', __('Activity', 'concierge')],
            'concierge-rules' => ['rules', __('Rules', 'concierge')],
            'concierge-settings' => ['settings', __('Settings', 'concierge')],
        ];
    }

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_notices', [self::class, 'proposal_notice']);
        add_action('admin_post_concierge_apply_proposal', [self::class, 'apply_proposal']);
        add_filter('plugin_action_links_' . plugin_basename(CONCIERGE_FILE), static function (array $links): array {
            array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=concierge-settings')) . '">' . esc_html__('Settings', 'concierge') . '</a>');
            return $links;
        });
    }

    /** The service bell, as WordPress wants menu icons: an SVG of shapes it can recolour (assets/menu-icon.svg). */
    private static function icon(): string
    {
        $svg = (string) file_get_contents(CONCIERGE_DIR . 'assets/menu-icon.svg'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own icon.
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public static function menu(): void
    {
        $hooks = [add_menu_page('Concierge', 'Concierge', 'manage_options', 'concierge', [self::class, 'render'], self::icon(), 81)];

        // Changes an AI proposed in drafts-only mode, waiting for review: counted as WordPress counts pending updates.
        $pending = current_user_can('manage_options') ? Proposals::pending_count() : 0;
        foreach (self::views() as $slug => [$view, $label]) {
            $menu = $label;
            if ($view === 'activity' && $pending > 0) {
                $menu .= sprintf(' <span class="awaiting-mod count-%1$d"><span class="pending-count">%1$d</span></span>', $pending);
            }
            $hooks[] = add_submenu_page('concierge', $label, $menu, 'manage_options', $slug, [self::class, 'render']);
        }
        foreach (array_filter($hooks) as $hook) {
            add_action("load-$hook", [self::class, 'assets']);
        }
    }

    public static function render(): void
    {
        $page = sanitize_key(wp_unslash((string) ($_GET['page'] ?? ''))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which menu page is open; nothing is changed.
        printf('<div class="wrap banco-wrap concierge-wrap"><div id="concierge-app" data-view="%s"></div></div>', esc_attr(self::views()[$page][0] ?? 'overview'));
    }

    public static function assets(): void
    {
        add_action('admin_enqueue_scripts', static function (): void {
            $asset_file = CONCIERGE_DIR . 'build/admin.asset.php';
            if (!is_readable($asset_file)) {
                return;
            }
            $asset = require $asset_file;
            wp_enqueue_script('concierge-admin', CONCIERGE_URL . 'build/admin.js', $asset['dependencies'], $asset['version'], true);
            wp_set_script_translations('concierge-admin', 'concierge', CONCIERGE_DIR . 'languages');
            $pages = [];
            foreach (self::views() as $slug => [$view]) {
                $pages[$view] = admin_url("admin.php?page=$slug");
            }
            wp_add_inline_script('concierge-admin', 'window.conciergeAdmin = ' . wp_json_encode([
                'site' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                'pages' => $pages,
                'enabled' => (bool) \Concierge\Settings::get('enabled'),
                'restRoot' => esc_url_raw(rest_url()),
                'nonce' => wp_create_nonce('wp_rest'),
                'icon' => CONCIERGE_URL . 'assets/icon.svg',
            ]) . ';', 'before');
            if (is_readable(CONCIERGE_DIR . 'build/admin.css')) {
                wp_enqueue_style('concierge-admin', CONCIERGE_URL . 'build/admin.css', ['wp-components'], $asset['version']);
            } else {
                wp_enqueue_style('wp-components');
            }
        });

        add_filter('admin_body_class', static fn (string $classes): string => "$classes banco-screen concierge-screen");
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

<?php

/**
 * Cache clearing across the common caching plugins, and Concierge's maintenance page.
 *
 * The maintenance page answers 503 with Retry-After to visitors only: logged-in editors,
 * the admin, REST, cron and WP-CLI keep working, so nobody is locked out of fixing things.
 */

declare(strict_types=1);

namespace Concierge\Site;

final class Maintenance
{
    public const OPTION = 'concierge_maintenance';

    public static function boot(): void
    {
        add_action('template_redirect', [self::class, 'gate'], 0);
    }

    /** @return array{enabled:bool,message:string,until:?string} */
    public static function state(): array
    {
        $state = get_option(self::OPTION, []);
        $state = is_array($state) ? $state : [];
        $until = isset($state['until']) ? (int) $state['until'] : 0;
        $enabled = !empty($state['enabled']) && ($until === 0 || $until > time());
        return ['enabled' => $enabled, 'message' => (string) ($state['message'] ?? ''), 'until' => $until > 0 ? gmdate('c', $until) : null];
    }

    public static function set(bool $enabled, string $message = '', ?int $until = null): void
    {
        update_option(self::OPTION, ['enabled' => $enabled, 'message' => sanitize_textarea_field($message), 'until' => $until], true);
    }

    public static function gate(): void
    {
        $state = self::state();
        if (!$state['enabled'] || current_user_can('edit_posts') || is_admin()) {
            return;
        }
        $retry = $state['until'] ? max(60, (int) strtotime($state['until']) - time()) : HOUR_IN_SECONDS;
        header('Retry-After: ' . $retry);
        $message = $state['message'] !== '' ? $state['message'] : __('We are making some improvements. Please come back soon.', 'concierge');
        wp_die(
            '<h1>' . esc_html(get_bloginfo('name')) . '</h1><p>' . nl2br(esc_html($message)) . '</p>',
            esc_html__('Back soon', 'concierge'),
            ['response' => 503]
        );
    }

    /** @return list<string> what was cleared */
    public static function flush_caches(): array
    {
        $done = [];
        if (wp_cache_flush()) {
            $done[] = 'object cache';
        }
        $calls = [
            'WP Rocket' => static fn () => function_exists('rocket_clean_domain') ? (rocket_clean_domain() || true) : null,
            'W3 Total Cache' => static fn () => function_exists('w3tc_flush_all') ? (w3tc_flush_all() || true) : null,
            'WP Super Cache' => static fn () => function_exists('wp_cache_clear_cache') ? (wp_cache_clear_cache() || true) : null,
            'SiteGround Optimizer' => static fn () => function_exists('sg_cachepress_purge_cache') ? (sg_cachepress_purge_cache() || true) : null,
            'Autoptimize' => static fn () => class_exists('autoptimizeCache') ? (\autoptimizeCache::clearall() || true) : null,
        ];
        foreach ($calls as $name => $call) {
            if ($call() !== null) {
                $done[] = $name;
            }
        }
        $actions = [
            'LiteSpeed Cache' => ['litespeed_purge_all', defined('LSCWP_V')],
            'WP Fastest Cache' => ['wpfc_clear_all_cache', class_exists('WpFastestCache')],
            'Breeze' => ['breeze_clear_all_cache', defined('BREEZE_VERSION')],
            'Hummingbird' => ['wphb_clear_page_cache', class_exists('Hummingbird\\WP_Hummingbird')],
        ];
        foreach ($actions as $name => [$hook, $present]) {
            if ($present) {
                do_action($hook); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the caching plugins' own purge actions
                $done[] = $name;
            }
        }
        if (defined('ELEMENTOR_VERSION') && class_exists('\Elementor\Plugin')) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
            $done[] = 'Elementor CSS';
        }
        /** Fires when Concierge clears caches, for hosts and plugins to clear theirs. */
        do_action('concierge_flush_caches');
        return $done;
    }
}

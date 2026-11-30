<?php

/**
 * site_info and site_health: what an AI needs to know before touching the site.
 */

declare(strict_types=1);

namespace Concierge\Site;

use Concierge\Abilities\Registry;
use Concierge\Connection;
use Concierge\Content\Languages;
use Concierge\Content\Posts;
use Concierge\Mcp\Tools;
use Concierge\Policy\Scopes;
use Concierge\Settings;

final class Overview
{
    /**
     * @param list<string> $sections
     * @return array<string,mixed>
     */
    public static function build(array $sections = []): array
    {
        $want = static fn (string $s): bool => $sections === [] || in_array($s, $sections, true);
        $out = [];

        if ($want('site')) {
            $out['site'] = [
                'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
                'tagline' => wp_specialchars_decode(get_bloginfo('description'), ENT_QUOTES),
                'url' => home_url('/'),
                'admin_url' => admin_url(),
                'language' => get_locale(),
                'timezone' => wp_timezone_string(),
                'now' => current_time('c'),
                'date_format' => get_option('date_format'),
                'wordpress' => get_bloginfo('version'),
                'multisite' => is_multisite(),
                'permalinks' => (string) get_option('permalink_structure') ?: 'plain',
                'front_page' => get_option('show_on_front') === 'page' ? ['page' => (int) get_option('page_on_front'), 'posts_page' => (int) get_option('page_for_posts')] : 'latest posts',
                'privacy_page' => (int) get_option('wp_page_for_privacy_policy'),
            ];
        }

        if ($want('you')) {
            $user = wp_get_current_user();
            $connection = Connection::current();
            $out['you'] = [
                'user_id' => $user->ID,
                'name' => $user->display_name,
                'roles' => array_values($user->roles),
                'can' => array_keys(array_filter([
                    'publish' => current_user_can('publish_posts'),
                    'edit_others' => current_user_can('edit_others_posts'),
                    'edit_pages' => current_user_can('edit_pages'),
                    'upload_files' => current_user_can('upload_files'),
                    'moderate_comments' => current_user_can('moderate_comments'),
                    'manage_categories' => current_user_can('manage_categories'),
                    'edit_theme_options' => current_user_can('edit_theme_options'),
                    'manage_options' => current_user_can('manage_options'),
                    'install_plugins' => current_user_can('install_plugins'),
                    'list_users' => current_user_can('list_users'),
                    'unfiltered_html' => current_user_can('unfiltered_html'),
                ])),
                'connection' => $connection ? [
                    'client' => $connection->client,
                    'via' => $connection->auth,
                    'scopes' => $connection->scopes ?? 'all (limited only by the role)',
                ] : null,
            ];
        }

        if ($want('content')) {
            $types = [];
            foreach (Posts::types() as $name => $type) {
                $counts = wp_count_posts($name);
                $types[] = array_filter([
                    'type' => $name,
                    'label' => $type->labels->name,
                    'hierarchical' => $type->hierarchical,
                    'published' => (int) ($counts->publish ?? 0),
                    'drafts' => (int) ($counts->draft ?? 0),
                    'taxonomies' => array_values(array_filter(get_object_taxonomies($name), static fn ($t) => !in_array($t, ['language', 'post_translations', 'post_format'], true))),
                    'templates' => array_keys(wp_get_theme()->get_page_templates(null, $name)) ?: null,
                ], static fn ($v) => $v !== null && $v !== []);
            }
            $taxonomies = [];
            foreach (get_taxonomies(['show_in_rest' => true], 'objects') as $name => $tax) {
                if (in_array($name, ['nav_menu', 'wp_pattern_category', 'language', 'post_translations', 'term_language', 'term_translations', 'wp_theme', 'wp_template_part_area'], true)) {
                    continue;
                }
                $taxonomies[] = ['taxonomy' => $name, 'label' => $tax->labels->name, 'hierarchical' => $tax->hierarchical, 'terms' => (int) wp_count_terms(['taxonomy' => $tax->name, 'hide_empty' => false])];
            }
            $media = wp_count_attachments();
            $out['content'] = [
                'types' => $types,
                'taxonomies' => $taxonomies,
                'media' => array_sum(array_map('intval', (array) $media)) - (int) ($media->trash ?? 0),
                'comments_pending' => (int) wp_count_comments()->moderated,
            ];
        }

        if ($want('theme')) {
            $theme = wp_get_theme();
            $out['theme'] = [
                'name' => $theme->get('Name'),
                'version' => $theme->get('Version'),
                'block_theme' => wp_is_block_theme(),
                'child_of' => $theme->parent() ? $theme->parent()->get('Name') : null,
                'menus' => array_keys(get_registered_nav_menus()),
                'page_builder' => defined('ELEMENTOR_VERSION') ? 'Elementor ' . ELEMENTOR_VERSION : null,
            ];
        }

        if ($want('plugins') && current_user_can('activate_plugins')) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $active = [];
            foreach (get_plugins() as $file => $data) {
                if (is_plugin_active($file)) {
                    $active[] = $data['Name'] . ' ' . $data['Version'];
                }
            }
            $out['plugins'] = $active;
        }

        if ($want('languages')) {
            $languages = Languages::all();
            $out['languages'] = $languages === [] ? null : ['provider' => Languages::provider(), 'languages' => $languages];
        }

        if ($want('rules')) {
            $out['rules'] = array_filter([
                'draft_only' => (bool) Settings::get('draft_only'),
                'protected_content' => array_map('intval', (array) Settings::get('protected_posts')) ?: null,
                'post_types_allowed' => (array) Settings::get('post_types') ?: null,
                'bulk_limit' => (int) Settings::get('bulk_limit'),
                'calls_per_minute' => (int) Settings::get('rate_limit') ?: null,
                'brief' => trim((string) Settings::get('brief')) ?: null,
            ], static fn ($v) => $v !== null && $v !== false);
        }

        if ($want('tools') && ($connection = Connection::current())) {
            $modules = [];
            foreach (Tools::visible($connection) as $tool) {
                $modules[$tool->module][] = $tool->mcp_name();
            }
            $out['tools'] = $modules;
            $available = Registry::modules();
            $out['integrations'] = array_keys(array_filter($available, static fn ($m) => $m['group'] === 'integration' && $m['available']));
            if ($connection->scopes !== null) {
                $missing = array_diff(array_keys(Scopes::all()), $connection->scopes);
                $out['permissions_not_granted'] = array_values($missing);
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public static function health(): array
    {
        global $wpdb;
        if (!class_exists('WP_Site_Health')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
        }
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        $health = \WP_Site_Health::get_instance();
        $results = [];
        foreach (\WP_Site_Health::get_tests()['direct'] as $test) {
            $callback = $test['test'];
            if (is_string($callback) && method_exists($health, 'get_test_' . $callback)) {
                $callback = [$health, 'get_test_' . $callback];
            }
            if (!is_callable($callback)) {
                continue;
            }
            try {
                $result = call_user_func($callback);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($result) || ($result['status'] ?? 'good') === 'good') {
                continue;
            }
            $results[] = [
                'status' => $result['status'],
                'label' => wp_strip_all_tags((string) $result['label']),
                'category' => $result['badge']['label'] ?? '',
                'details' => trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags((string) ($result['description'] ?? '')))),
            ];
        }
        usort($results, static fn ($a, $b) => ($a['status'] === 'critical' ? 0 : 1) <=> ($b['status'] === 'critical' ? 0 : 1));
        return [
            'wordpress' => get_bloginfo('version'),
            'php' => PHP_VERSION,
            'database' => $wpdb->db_server_info(),
            'server' => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '',
            'memory_limit' => ini_get('memory_limit'),
            'debug' => defined('WP_DEBUG') && WP_DEBUG,
            'environment' => wp_get_environment_type(),
            'object_cache' => wp_using_ext_object_cache(),
            'https' => is_ssl() || str_starts_with(home_url(), 'https://'),
            'issues' => $results,
            'all_good' => $results === [],
        ];
    }
}

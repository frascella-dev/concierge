<?php

/**
 * Snapshot and restore for the objects beyond posts, terms, options, comments and users:
 * media details, menus, templates, global styles, custom CSS, plugin and theme activation.
 *
 * Kept here, loaded on every request, so undo works wherever it is triggered (a tool, the
 * admin screen, WP-CLI) without loading the tool modules.
 */

declare(strict_types=1);

namespace Concierge\Audit;

use Concierge\Safety\SafeActivation;
use Concierge\Site\Menus;
use Concierge\Site\Rest;
use WP_Error;

final class Handlers
{
    /** @var array<string,array{snapshot:callable(string):mixed,revert:callable(string,mixed):(bool|WP_Error)}> */
    private static array $extra = [];

    /**
     * Teaches undo a new kind of object (integrations call this at boot, so it works on every
     * request and survives the test suite's hook resets).
     *
     * @param callable(string):mixed $snapshot the object's state now (null: it does not exist)
     * @param callable(string,mixed):(bool|WP_Error) $revert puts a snapshot back
     */
    public static function extend(string $type, callable $snapshot, callable $revert): void
    {
        self::$extra[$type] = ['snapshot' => $snapshot, 'revert' => $revert];
    }

    /** Whether this class knows the type. */
    public static function handles(string $type): bool
    {
        return isset(self::$extra[$type]) || in_array($type, ['media', 'menu', 'template', 'global_styles', 'custom_css', 'plugin', 'theme', 'meta'], true);
    }

    /**
     * Some fields of an object's metadata, for changes stored outside the object itself
     * (SEO fields, page-builder data). The id is "post:42:key1,key2" (or term, user).
     *
     * @return array{0:string,1:int,2:list<string>}
     */
    public static function parse_meta_ref(string $ref): array
    {
        [$kind, $object, $keys] = array_pad(explode(':', $ref, 3), 3, '');
        return [$kind, (int) $object, array_values(array_filter(explode(',', $keys)))];
    }

    /** @param list<string> $keys */
    public static function meta_ref(string $kind, int $object_id, array $keys): string
    {
        return $kind . ':' . $object_id . ':' . implode(',', $keys);
    }

    /**
     * The current values of some meta keys (null for a missing key).
     *
     * @param list<string> $keys
     * @return array<string,mixed>
     */
    public static function meta_values(string $kind, int $object_id, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $values = get_metadata_raw($kind, $object_id, $key, false);
            $out[$key] = is_array($values) && $values !== [] ? maybe_unserialize($values[0]) : null;
        }
        return $out;
    }

    private static function can_edit_meta(string $kind, int $object_id): bool
    {
        return match ($kind) {
            'post' => current_user_can('edit_post', $object_id),
            'term' => current_user_can('edit_term', $object_id),
            'user' => current_user_can('edit_user', $object_id),
            default => false,
        };
    }

    public static function snapshot(string $type, string $id): mixed
    {
        if (isset(self::$extra[$type])) {
            return (self::$extra[$type]['snapshot'])($id);
        }
        switch ($type) {
            case 'meta':
                [$kind, $object, $keys] = self::parse_meta_ref($id);
                return in_array($kind, ['post', 'term', 'user'], true) ? self::meta_values($kind, $object, $keys) : null;
            case 'media':
                return get_post((int) $id) ? self::media((int) $id) : null;
            case 'menu':
                return Menus::snapshot((int) $id);
            case 'template':
                [$template_type, $template_id] = array_pad(explode('|', $id, 2), 2, '');
                $template = get_block_template($template_id, $template_type);
                return $template ? ['content' => $template->content] : null;
            case 'global_styles':
                $current = Rest::call('GET', '/wp/v2/global-styles/' . (int) $id, ['context' => 'edit']);
                return is_wp_error($current) ? null : ['styles' => $current['styles'] ?? [], 'settings' => $current['settings'] ?? []];
            case 'custom_css':
                return ['css' => wp_get_custom_css($id)];
            case 'plugin':
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
                return ['active' => is_plugin_active($id)];
            case 'theme':
                return $id === 'active' ? ['stylesheet' => get_stylesheet()] : null;
        }
        return null;
    }

    /** @return array<string,mixed> */
    public static function media(int $id): array
    {
        return [
            'post_title' => (string) get_post_field('post_title', $id),
            'post_excerpt' => (string) get_post_field('post_excerpt', $id),
            'post_content' => (string) get_post_field('post_content', $id),
            'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
        ];
    }

    public static function revert(string $type, string $id, mixed $before): bool|WP_Error
    {
        if (isset(self::$extra[$type])) {
            return (self::$extra[$type]['revert'])($id, $before);
        }
        switch ($type) {
            case 'meta':
                [$kind, $object, $keys] = self::parse_meta_ref($id);
                if (!self::can_edit_meta($kind, $object)) {
                    return new WP_Error('forbidden', 'Your account cannot edit this item.');
                }
                foreach ($keys as $key) {
                    $value = is_array($before) ? ($before[$key] ?? null) : null;
                    if ($value === null) {
                        delete_metadata($kind, $object, $key);
                    } else {
                        update_metadata($kind, $object, $key, wp_slash($value));
                    }
                }
                if ($kind === 'post') {
                    clean_post_cache($object);
                }
                return true;
            case 'media':
                if (!is_array($before) || !current_user_can('edit_post', (int) $id)) {
                    return new WP_Error('forbidden', 'This file\'s details cannot be restored.');
                }
                wp_update_post(wp_slash(['ID' => (int) $id, 'post_title' => $before['post_title'], 'post_excerpt' => $before['post_excerpt'], 'post_content' => $before['post_content']]));
                update_post_meta((int) $id, '_wp_attachment_image_alt', $before['alt']);
                return true;

            case 'menu':
                if (!current_user_can('edit_theme_options')) {
                    return new WP_Error('forbidden', 'Your account cannot edit menus.');
                }
                if ($before === null) {
                    wp_delete_nav_menu((int) $id);
                    return true;
                }
                return Menus::restore((int) $id, (array) $before);

            case 'template':
                if (!current_user_can('edit_theme_options') || !is_array($before)) {
                    return new WP_Error('forbidden', 'Your account cannot edit templates.');
                }
                [$template_type, $template_id] = array_pad(explode('|', $id, 2), 2, '');
                $base = $template_type === 'wp_template' ? 'templates' : 'template-parts';
                $result = ($before['source'] ?? '') === 'theme'
                    // It was the theme's own: drop the customised copy.
                    ? Rest::call('DELETE', '/wp/v2/' . $base . '/' . $template_id, ['force' => true])
                    : Rest::call('POST', '/wp/v2/' . $base . '/' . $template_id, ['content' => (string) $before['content']]);
                return is_wp_error($result) ? $result : true;

            case 'global_styles':
                if (!current_user_can('edit_theme_options') || !is_array($before)) {
                    return new WP_Error('forbidden', 'Your account cannot edit global styles.');
                }
                $result = Rest::call('POST', '/wp/v2/global-styles/' . (int) $id, [
                    'styles' => $before['styles'] ?: new \stdClass(),
                    'settings' => $before['settings'] ?: new \stdClass(),
                ]);
                return is_wp_error($result) ? $result : true;

            case 'custom_css':
                if (!current_user_can('edit_css') || !is_array($before)) {
                    return new WP_Error('forbidden', 'Your account cannot edit CSS.');
                }
                $result = wp_update_custom_css_post((string) $before['css'], ['stylesheet' => $id]);
                return is_wp_error($result) ? $result : true;

            case 'plugin':
                if (!current_user_can('activate_plugins') || !is_array($before) || !isset($before['active'])) {
                    return new WP_Error('not_revertable', 'Installing, updating and deleting plugins cannot be undone automatically.');
                }
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
                if ($before['active']) {
                    $result = SafeActivation::activate_plugin($id);
                    return is_wp_error($result) ? $result : true;
                }
                if ($id === plugin_basename(CONCIERGE_FILE)) {
                    return new WP_Error('forbidden', 'Concierge cannot deactivate itself.');
                }
                deactivate_plugins($id);
                return true;

            case 'theme':
                if ($id !== 'active' || !is_array($before) || !current_user_can('switch_themes')) {
                    return new WP_Error('not_revertable', 'Installing and deleting themes cannot be undone automatically.');
                }
                $result = SafeActivation::switch_theme((string) $before['stylesheet']);
                return is_wp_error($result) ? $result : true;
        }
        return new WP_Error('not_revertable', sprintf('Changes to %s cannot be reverted automatically.', $type));
    }
}

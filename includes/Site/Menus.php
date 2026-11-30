<?php

/**
 * Classic menus as trees: read, write wholesale, snapshot and restore.
 */

declare(strict_types=1);

namespace Concierge\Site;

use WP_Error;

final class Menus
{
    /** @return list<array<string,mixed>> */
    public static function tree(int $menu_id): array
    {
        $items = wp_get_nav_menu_items($menu_id, ['update_post_term_cache' => false]) ?: [];
        $nodes = [];
        foreach ($items as $item) {
            $nodes[(int) $item->ID] = array_filter([
                'id' => (int) $item->ID,
                'title' => html_entity_decode((string) $item->title, ENT_QUOTES, 'UTF-8'),
                'type' => $item->type === 'custom' ? 'custom' : (string) $item->object,
                'object_id' => $item->type === 'custom' ? null : (int) $item->object_id,
                'url' => (string) $item->url,
                'target' => $item->target ?: null,
                'classes' => array_values(array_filter((array) $item->classes)) ?: null,
                'parent' => (int) $item->menu_item_parent,
            ], static fn ($v) => $v !== null);
        }
        $children = [];
        foreach ($nodes as $id => $node) {
            $children[$node['parent']][] = $id;
        }
        $build = static function (int $parent) use (&$build, $nodes, $children): array {
            $out = [];
            foreach ($children[$parent] ?? [] as $id) {
                $node = $nodes[$id];
                unset($node['parent']);
                $kids = $build($id);
                if ($kids !== []) {
                    $node['children'] = $kids;
                }
                $out[] = $node;
            }
            return $out;
        };
        $tree = $build(0);
        // Items whose parent is gone are shown at the top level rather than lost.
        foreach ($nodes as $id => $node) {
            if ($node['parent'] !== 0 && !isset($nodes[$node['parent']])) {
                unset($node['parent']);
                $tree[] = $node;
            }
        }
        return $tree;
    }

    /** @param list<array<string,mixed>> $items */
    public static function write(int $menu_id, array $items, int $parent = 0): bool|WP_Error
    {
        foreach ($items as $position => $item) {
            $type = (string) ($item['type'] ?? 'custom');
            $args = [
                'menu-item-title' => (string) ($item['title'] ?? ''),
                'menu-item-status' => 'publish',
                'menu-item-parent-id' => $parent,
                'menu-item-position' => $position + 1,
                'menu-item-target' => (string) ($item['target'] ?? ''),
                'menu-item-classes' => implode(' ', (array) ($item['classes'] ?? [])),
            ];
            if ($type === 'custom') {
                $args['menu-item-type'] = 'custom';
                $args['menu-item-url'] = esc_url_raw((string) ($item['url'] ?? '#'));
            } elseif (taxonomy_exists($type)) {
                $args['menu-item-type'] = 'taxonomy';
                $args['menu-item-object'] = $type;
                $args['menu-item-object-id'] = (int) ($item['object_id'] ?? 0);
            } elseif (post_type_exists($type)) {
                $args['menu-item-type'] = 'post_type';
                $args['menu-item-object'] = $type;
                $args['menu-item-object-id'] = (int) ($item['object_id'] ?? 0);
                if (!get_post($args['menu-item-object-id'])) {
                    return new WP_Error('invalid_item', sprintf('Menu item "%s": no %s with id %d.', $args['menu-item-title'], $type, $args['menu-item-object-id']), ['status' => 400]);
                }
            } else {
                return new WP_Error('invalid_item', sprintf('Menu item type "%s" is not custom, a post type or a taxonomy.', $type), ['status' => 400]);
            }
            $id = wp_update_nav_menu_item($menu_id, 0, $args);
            if (is_wp_error($id)) {
                return $id;
            }
            if (!empty($item['children']) && is_array($item['children'])) {
                $result = self::write($menu_id, $item['children'], (int) $id);
                if (is_wp_error($result)) {
                    return $result;
                }
            }
        }
        return true;
    }

    /** @return array{name:string,items:list<array<string,mixed>>,locations:list<string>}|null */
    public static function snapshot(int $menu_id): ?array
    {
        $menu = wp_get_nav_menu_object($menu_id);
        if (!$menu) {
            return null;
        }
        $locations = array_keys(array_filter(get_nav_menu_locations(), static fn ($id) => (int) $id === $menu_id));
        return ['name' => $menu->name, 'items' => self::tree($menu_id), 'locations' => array_values(array_map('strval', $locations))];
    }

    /** Replaces the menu's name and items with $state. @param array<string,mixed> $state */
    public static function restore(int $menu_id, array $state): bool|WP_Error
    {
        foreach (wp_get_nav_menu_items($menu_id) ?: [] as $item) {
            wp_delete_post((int) $item->ID, true);
        }
        if (!empty($state['name'])) {
            wp_update_nav_menu_object($menu_id, ['menu-name' => (string) $state['name']]);
        }
        return self::write($menu_id, (array) ($state['items'] ?? []));
    }
}

<?php

/**
 * Appearance: menus (classic) and navigation (block themes), templates and template parts,
 * global styles, widgets, theme options and custom CSS.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;
use Concierge\Content\Format;
use Concierge\Site\Menus;
use Concierge\Site\Rest;

$template_id = ['type' => 'string', 'description' => 'Template id as "theme//slug", e.g. "twentytwentyfive//single".'];

return [
    'menus-list' => [
        'label' => 'List menus',
        'description' => 'The site\'s menus: classic menus with their theme locations, and block-theme navigation menus.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_theme_options',
        'execute' => static function (array $in): array {
            $locations = get_nav_menu_locations();
            $registered = get_registered_nav_menus();
            $menus = [];
            foreach (wp_get_nav_menus() as $menu) {
                $menus[] = [
                    'id' => (int) $menu->term_id,
                    'name' => $menu->name,
                    'items' => (int) $menu->count,
                    'locations' => array_keys(array_filter($locations, static fn ($id) => (int) $id === (int) $menu->term_id)),
                ];
            }
            $navigation = [];
            foreach (get_posts(['post_type' => 'wp_navigation', 'posts_per_page' => 50, 'post_status' => ['publish', 'draft']]) as $nav) {
                $navigation[] = ['id' => $nav->ID, 'title' => $nav->post_title, 'status' => $nav->post_status];
            }
            return ['menus' => $menus, 'locations' => $registered, 'navigation' => $navigation, 'block_theme' => wp_is_block_theme()];
        },
    ],

    'menu-get' => [
        'label' => 'Read a menu',
        'description' => 'A classic menu\'s items as a tree: title, type (custom, page, post, category…), linked id or URL.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_theme_options',
        'input' => ['id' => ['type' => 'integer', 'minimum' => 1]],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $state = Menus::snapshot((int) $in['id']);
            return $state ? ['id' => (int) $in['id']] + $state : new WP_Error('not_found', 'No menu with that id.', ['status' => 404]);
        },
    ],

    'menu-update' => [
        'label' => 'Write a menu',
        'description' => 'Creates a classic menu (no id) or replaces an existing menu\'s items with the tree you give. Items: {title, type: "custom" with url, or a post type/taxonomy with object_id, children: [...]}. Optionally assigns theme locations.',
        'scope' => 'content:write',
        'capability' => 'edit_theme_options',
        'input' => [
            'id' => ['type' => 'integer', 'minimum' => 1],
            'name' => ['type' => 'string'],
            'items' => ['type' => 'array', 'items' => ['type' => 'object']],
            'locations' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'execute' => static function (array $in): array|WP_Error {
            $id = (int) ($in['id'] ?? 0);
            $before = null;
            if ($id > 0) {
                $before = Menus::snapshot($id);
                if ($before === null) {
                    return new WP_Error('not_found', 'No menu with that id.', ['status' => 404]);
                }
            } else {
                if (empty($in['name'])) {
                    return new WP_Error('missing', 'A new menu needs a name.', ['status' => 400]);
                }
                $id = wp_create_nav_menu((string) $in['name']);
                if (is_wp_error($id)) {
                    return $id;
                }
            }
            $state = [
                'name' => (string) ($in['name'] ?? ($before['name'] ?? '')),
                'items' => isset($in['items']) ? (array) $in['items'] : ($before['items'] ?? []),
            ];
            $result = Menus::restore((int) $id, $state);
            if (is_wp_error($result)) {
                return $result;
            }
            if (isset($in['locations'])) {
                $registered = get_registered_nav_menus();
                $locations = get_nav_menu_locations();
                foreach ((array) $in['locations'] as $location) {
                    if (!isset($registered[$location])) {
                        return new WP_Error('invalid_location', sprintf('Unknown menu location "%s". Locations: %s.', $location, implode(', ', array_keys($registered))), ['status' => 400]);
                    }
                    $locations[$location] = (int) $id;
                }
                set_theme_mod('nav_menu_locations', $locations);
            }
            ChangeSet::record('menu', (int) $id, $before, Menus::snapshot((int) $id), ($before ? 'Rewrote' : 'Created') . ' menu "' . $state['name'] . '"');
            return ['id' => (int) $id] + (array) Menus::snapshot((int) $id);
        },
    ],

    'navigation-get' => [
        'label' => 'Read block navigation',
        'description' => 'A block-theme navigation menu (wp_navigation): its blocks as markup.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_theme_options',
        'input' => ['id' => ['type' => 'integer', 'minimum' => 1]],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $nav = get_post((int) $in['id']);
            if (!$nav || $nav->post_type !== 'wp_navigation') {
                return new WP_Error('not_found', 'No navigation with that id.', ['status' => 404]);
            }
            return ['id' => $nav->ID, 'title' => $nav->post_title, 'blocks' => $nav->post_content];
        },
    ],

    'navigation-update' => [
        'label' => 'Write block navigation',
        'description' => 'Replaces a block-theme navigation\'s content: navigation-link / navigation-submenu / page-list blocks as markup, e.g. <!-- wp:navigation-link {"label":"About","type":"page","id":2,"url":"/about/","kind":"post-type"} /-->.',
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => ['id' => ['type' => 'integer', 'minimum' => 1], 'title' => ['type' => 'string'], 'blocks' => ['type' => 'string']],
        'required' => ['id', 'blocks'],
        'execute' => static function (array $in): array|WP_Error {
            $nav = get_post((int) $in['id']);
            if (!$nav || $nav->post_type !== 'wp_navigation') {
                return new WP_Error('not_found', 'No navigation with that id.', ['status' => 404]);
            }
            $before = Snapshot::post($nav->ID);
            $data = ['ID' => $nav->ID, 'post_content' => (string) $in['blocks']];
            if (isset($in['title'])) {
                $data['post_title'] = (string) $in['title'];
            }
            $saved = wp_update_post(wp_slash($data), true);
            if (is_wp_error($saved)) {
                return $saved;
            }
            ChangeSet::record('post', $nav->ID, $before, Snapshot::post($nav->ID), 'Updated navigation "' . $nav->post_title . '"');
            return ['id' => $nav->ID, 'title' => get_the_title($nav->ID)];
        },
    ],

    'templates-list' => [
        'label' => 'List templates',
        'description' => 'Block-theme templates (single, page, archive…) and template parts (header, footer…): id, title, where they come from (theme or customised).',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => ['type' => ['type' => 'string', 'enum' => ['wp_template', 'wp_template_part'], 'default' => 'wp_template']],
        'execute' => static function (array $in): array|WP_Error {
            if (!wp_is_block_theme()) {
                return new WP_Error('not_block_theme', 'The active theme is not a block theme: it has no editable templates.', ['status' => 400]);
            }
            $out = [];
            foreach (get_block_templates([], (string) $in['type']) as $template) {
                $out[] = array_filter([
                    'id' => $template->id,
                    'slug' => $template->slug,
                    'title' => $template->title,
                    'description' => $template->description,
                    'source' => $template->source,
                    'customized' => $template->source === 'custom',
                    'area' => $template->area ?? null,
                ], static fn ($v) => $v !== null && $v !== '');
            }
            return ['templates' => $out];
        },
    ],

    'template-get' => [
        'label' => 'Read a template',
        'description' => 'A template\'s or template part\'s blocks (markup).',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => ['id' => $template_id, 'type' => ['type' => 'string', 'enum' => ['wp_template', 'wp_template_part'], 'default' => 'wp_template']],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $template = get_block_template((string) $in['id'], (string) $in['type']);
            if (!$template) {
                return new WP_Error('not_found', 'No such template. See templates_list.', ['status' => 404]);
            }
            return ['id' => $template->id, 'title' => $template->title, 'source' => $template->source, 'content' => $template->content];
        },
    ],

    'template-update' => [
        'label' => 'Edit a template',
        'description' => 'Saves new content for a template or template part. A theme template becomes a customised copy (the theme\'s file is never changed; "Clear customizations" in the Site Editor brings the original back).',
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => [
            'id' => $template_id,
            'type' => ['type' => 'string', 'enum' => ['wp_template', 'wp_template_part'], 'default' => 'wp_template'],
            'content' => ['type' => 'string', 'description' => 'Block markup (Markdown is converted).'],
        ],
        'required' => ['id', 'content'],
        'execute' => static function (array $in): array|WP_Error {
            $type = (string) $in['type'];
            $template = get_block_template((string) $in['id'], $type);
            if (!$template) {
                return new WP_Error('not_found', 'No such template. See templates_list.', ['status' => 404]);
            }
            $base = $type === 'wp_template' ? 'templates' : 'template-parts';
            $before = ['content' => $template->content, 'source' => $template->source, 'wp_id' => $template->wp_id];
            $content = Format::input((string) $in['content'], 'auto', 'page');
            $result = Rest::call('POST', '/wp/v2/' . $base . '/' . $template->id, ['content' => $content]);
            if (is_wp_error($result)) {
                return $result;
            }
            ChangeSet::record('template', $type . '|' . $template->id, $before, ['content' => $content], 'Edited ' . ($type === 'wp_template' ? 'template' : 'template part') . ' "' . $template->title . '"');
            return ['id' => $template->id, 'saved' => true, 'source' => 'custom'];
        },
    ],

    'global-styles-get' => [
        'label' => 'Read global styles',
        'description' => 'The site\'s design settings and styles from theme.json (palette, typography, spacing, element and block styles), with the customisations made in the Site Editor.',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => ['part' => ['type' => 'string', 'enum' => ['settings', 'styles', 'both'], 'default' => 'both']],
        'execute' => static function (array $in): array {
            $out = [];
            if ($in['part'] !== 'styles') {
                $settings = wp_get_global_settings();
                $out['settings'] = array_intersect_key($settings, array_flip(['color', 'typography', 'spacing', 'layout', 'border', 'shadow']));
            }
            if ($in['part'] !== 'settings') {
                $out['styles'] = wp_get_global_styles();
            }
            $out['customized'] = class_exists('WP_Theme_JSON_Resolver') ? WP_Theme_JSON_Resolver::get_user_data()->get_raw_data() : null;
            return $out;
        },
    ],

    'global-styles-update' => [
        'label' => 'Change global styles',
        'description' => 'Merges changes into the site\'s customised global styles (as the Site Editor\'s Styles panel does): {"styles": {"color": {"background": "#fff"}, "elements": {"link": {"color": {"text": "var(--wp--preset--color--primary)"}}}}, "settings": {...}}. Block themes only.',
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => ['styles' => ['type' => 'object'], 'settings' => ['type' => 'object']],
        'execute' => static function (array $in): array|WP_Error {
            if (!wp_is_block_theme() || !class_exists('WP_Theme_JSON_Resolver')) {
                return new WP_Error('not_block_theme', 'Global styles need a block theme.', ['status' => 400]);
            }
            $id = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
            $current = Rest::call('GET', '/wp/v2/global-styles/' . $id, ['context' => 'edit']);
            if (is_wp_error($current)) {
                return $current;
            }
            $before = ['styles' => $current['styles'] ?? [], 'settings' => $current['settings'] ?? []];
            $styles = array_replace_recursive((array) ($current['styles'] ?? []), (array) ($in['styles'] ?? []));
            $settings = array_replace_recursive((array) ($current['settings'] ?? []), (array) ($in['settings'] ?? []));
            $result = Rest::call('POST', '/wp/v2/global-styles/' . $id, ['styles' => $styles ?: new stdClass(), 'settings' => $settings ?: new stdClass()]);
            if (is_wp_error($result)) {
                return $result;
            }
            ChangeSet::record('global_styles', $id, $before, ['styles' => $styles, 'settings' => $settings], 'Changed global styles');
            return ['saved' => true, 'styles' => $styles, 'settings' => $settings];
        },
    ],

    'widgets-list' => [
        'label' => 'List widgets',
        'description' => 'Widget areas (sidebars) and the widgets in them, for themes that have them.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_theme_options',
        'execute' => static function (array $in): array|WP_Error {
            $sidebars = Rest::call('GET', '/wp/v2/sidebars', ['context' => 'edit']);
            if (is_wp_error($sidebars)) {
                return $sidebars;
            }
            $widgets = Rest::call('GET', '/wp/v2/widgets', ['context' => 'edit']);
            $by_area = [];
            foreach (is_wp_error($widgets) ? [] : $widgets as $widget) {
                $by_area[$widget['sidebar']][] = array_filter([
                    'id' => $widget['id'],
                    'type' => $widget['id_base'],
                    'content' => $widget['instance']['raw']['content'] ?? null,
                    'settings' => $widget['id_base'] !== 'block' ? ($widget['instance']['raw'] ?? null) : null,
                ], static fn ($v) => $v !== null);
            }
            $out = [];
            foreach ($sidebars as $sidebar) {
                $out[] = ['id' => $sidebar['id'], 'name' => $sidebar['name'], 'widgets' => $by_area[$sidebar['id']] ?? []];
            }
            return ['areas' => $out];
        },
    ],

    'widget-save' => [
        'label' => 'Save a widget',
        'description' => 'Adds a block widget to a widget area (no id) or changes one (id), with its content as block markup or Markdown. delete: true removes the widget.',
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => [
            'id' => ['type' => 'string'],
            'area' => ['type' => 'string', 'description' => 'Widget area id from widgets_list (for new widgets).'],
            'content' => ['type' => 'string'],
            'delete' => ['type' => 'boolean', 'default' => false],
        ],
        'execute' => static function (array $in): array|WP_Error {
            if (!empty($in['delete'])) {
                if (empty($in['id'])) {
                    return new WP_Error('missing', 'id is required to delete.', ['status' => 400]);
                }
                $result = Rest::call('DELETE', '/wp/v2/widgets/' . $in['id'], ['force' => true]);
                if (!is_wp_error($result)) {
                    ChangeSet::touch('widget', (string) $in['id']);
                }
                return is_wp_error($result) ? $result : ['deleted' => true, 'id' => $in['id']];
            }
            $content = Format::input((string) ($in['content'] ?? ''), 'auto', 'page');
            if (!empty($in['id'])) {
                $result = Rest::call('PUT', '/wp/v2/widgets/' . $in['id'], ['instance' => ['raw' => ['content' => $content]]]);
            } else {
                if (empty($in['area'])) {
                    return new WP_Error('missing', 'area is required for a new widget.', ['status' => 400]);
                }
                $result = Rest::call('POST', '/wp/v2/widgets', ['id_base' => 'block', 'sidebar' => $in['area'], 'instance' => ['raw' => ['content' => $content]]]);
            }
            if (is_wp_error($result)) {
                return $result;
            }
            ChangeSet::touch('widget', (string) ($result['id'] ?? ''));
            return ['id' => $result['id'] ?? null, 'area' => $result['sidebar'] ?? null, 'saved' => true];
        },
    ],

    'custom-css-get' => [
        'label' => 'Read custom CSS',
        'description' => 'The site\'s Additional CSS.',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'edit_css',
        'execute' => static fn (array $in): array => ['css' => wp_get_custom_css()],
    ],

    'custom-css-update' => [
        'label' => 'Change custom CSS',
        'description' => 'Replaces the site\'s Additional CSS (append: true adds to it instead).',
        'scope' => 'site:manage',
        'capability' => 'edit_css',
        'input' => ['css' => ['type' => 'string'], 'append' => ['type' => 'boolean', 'default' => false]],
        'required' => ['css'],
        'execute' => static function (array $in): array|WP_Error {
            $before = wp_get_custom_css();
            $css = $in['append'] ? rtrim($before) . "\n\n" . $in['css'] : (string) $in['css'];
            $result = wp_update_custom_css_post($css);
            if (is_wp_error($result)) {
                return $result;
            }
            ChangeSet::record('custom_css', get_stylesheet(), ['css' => $before], ['css' => $css], 'Changed Additional CSS');
            return ['saved' => true, 'length' => strlen($css)];
        },
    ],

    'theme-mods-get' => [
        'label' => 'Read theme options',
        'description' => 'The active theme\'s options (Customizer values: logo, colours, header, footer text…).',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'execute' => static function (array $in): array {
            $mods = get_theme_mods() ?: [];
            unset($mods['nav_menu_locations'], $mods['custom_css_post_id'], $mods['sidebars_widgets']);
            return ['theme' => get_stylesheet(), 'options' => Concierge\Audit\Redactor::redact($mods)];
        },
    ],

    'theme-mods-update' => [
        'label' => 'Change theme options',
        'description' => 'Sets Customizer values of the active theme ({"key": value}; null removes one). Use keys from theme_mods_get.',
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => ['options' => ['type' => 'object']],
        'required' => ['options'],
        'execute' => static function (array $in): array|WP_Error {
            $before = get_theme_mods() ?: [];
            foreach ((array) $in['options'] as $key => $value) {
                if (in_array($key, ['nav_menu_locations', 'custom_css_post_id', 'sidebars_widgets'], true) || Concierge\Audit\Redactor::is_secret_key((string) $key)) {
                    return new WP_Error('forbidden', sprintf('"%s" is changed with its own tool, not here.', $key), ['status' => 400]);
                }
                $value === null ? remove_theme_mod((string) $key) : set_theme_mod((string) $key, $value);
            }
            ChangeSet::record('option', 'theme_mods_' . get_stylesheet(), ['exists' => true, 'value' => $before], ['exists' => true, 'value' => get_theme_mods()], 'Changed theme options');
            return ['saved' => array_keys((array) $in['options'])];
        },
    ],
];

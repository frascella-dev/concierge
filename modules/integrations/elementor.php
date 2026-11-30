<?php

/**
 * Elementor: read a page as a tree of elements, change elements by id in one save, know the
 * widgets and their settings, use saved templates, and the site kit's global colors and fonts.
 *
 * Loaded only when Elementor is active. Saves go through Elementor's Document API.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Integrations\Elementor;

$can_post = static fn (string $cap, mixed $id, string $general): bool => empty($id) || !get_post((int) $id)
    ? current_user_can($general)
    : current_user_can($cap, (int) $id);

$document_info = static function (WP_Post $post): array {
    $document = Elementor::document($post->ID);
    $out = [
        'id' => $post->ID,
        'title' => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
        'type' => $post->post_type,
        'status' => $post->post_status,
        'built_with_elementor' => Elementor::is_built($post->ID),
    ];
    $template = (string) get_post_meta($post->ID, '_wp_page_template', true);
    if ($template !== '' && $template !== 'default') {
        $out['page_template'] = $template;
    }
    if (!is_wp_error($document)) {
        $out['edit_url'] = (string) $document->get_edit_url();
    }
    return $out;
};

$element_schema = [
    'type' => 'object',
    'description' => 'A widget as {"widget": "heading", "settings": {"title": "Hello", "header_size": "h2"}}, or a full element {"elType": "container"|"section"|"column"|"widget"|"e-flexbox"…, "widgetType": "…" (widgets), "settings": {…}, "elements": [children]}. Ids are generated.',
];

return [
    'elementor-get' => [
        'label' => 'Read an Elementor page',
        'description' => 'The elements of a page built with Elementor, as a tree: each element\'s id, elType (container, section, column, widget, or an atomic e-* type), widgetType, the text a visitor reads and its children. Use the ids with elementor_edit. Set element to read one element in full (all its settings), or settings: true to include every element\'s settings in the tree. Elementor templates (from elementor_templates_list) can be read too.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => static fn (array $in): bool => $can_post('read_post', $in['id'] ?? null, 'read'),
        'input' => [
            'id' => Schema::id(),
            'element' => ['type' => 'string', 'description' => 'One element id: returns it with all its settings and its children.'],
            'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30, 'default' => 8],
            'settings' => ['type' => 'boolean', 'default' => false, 'description' => 'Include every element\'s settings (larger output).'],
        ],
        'required' => ['id'],
        'execute' => static function (array $in) use ($document_info): array|WP_Error {
            $post = Elementor::find((int) $in['id'], 'read_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $source = Elementor::editing($post);
            $out = $document_info($post);
            if ($source->ID !== $post->ID) {
                $out['pending_proposal'] = $source->ID;
                $out['note'] = 'Showing the pending proposal for this page (drafts-only mode): your edits go there.';
            }
            $elements = Elementor::elements($source->ID);
            if (!$out['built_with_elementor']) {
                $out['note'] = 'This page is not built with Elementor. Edit it with content_update or blocks_edit, or start an Elementor layout with elementor_edit and convert: true.';
                $out['elements'] = [];
                return $out;
            }
            if (!empty($in['element'])) {
                $path = Elementor::locate($elements, (string) $in['element']);
                if ($path === null) {
                    return new WP_Error('not_found', sprintf('No element with id "%s" on this page.', $in['element']), ['status' => 404]);
                }
                $node = (array) Elementor::at($elements, $path);
                $children = is_array($node['elements'] ?? null) ? array_values($node['elements']) : [];
                unset($node['elements']);
                $node['settings'] = !empty($node['settings']) ? $node['settings'] : new stdClass();
                $node['children'] = Elementor::outline($children, max(1, (int) $in['depth'] - 1));
                $out['element'] = $node;
                return $out;
            }
            $out['elements'] = Elementor::outline($elements, (int) $in['depth'], (bool) $in['settings']);
            return $out;
        },
    ],

    'elementor-edit' => [
        'label' => 'Edit an Elementor page',
        'description' => 'Changes elements of an Elementor page by id (from elementor_get), in one save and one revision. Operations run in order: update (merge settings into element id; null removes a setting; __globals__ is merged key by key), insert (element, placed before/after element id, or inside_start/inside_end of it; without id, at the top/bottom of the page; a widget put on the page is wrapped in a container), remove (id), move (id to the position relative to element "to"; without "to", inside_start/inside_end of the page), duplicate (id, the copy goes right after it). Classic widget settings are plain values (elementor_widget_schema lists them); atomic e-* elements take typed props {"$$type": "string", "value": "…"} (plain values are wrapped for you). Layout rules: sections hold columns, columns hold widgets and inner sections, containers hold widgets and containers. With convert: true, a page not yet built with Elementor becomes an Elementor page (its current content kept in a Text Editor widget).',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => $can_post('edit_post', $in['id'] ?? null, 'edit_posts'),
        'input' => [
            'id' => Schema::id(),
            'operations' => [
                'type' => 'array',
                'minItems' => 1,
                'maxItems' => 50,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'op' => ['type' => 'string', 'enum' => ['update', 'insert', 'remove', 'move', 'duplicate']],
                        'id' => ['type' => 'string', 'description' => 'The element to change, or the reference element for insert.'],
                        'settings' => ['type' => 'object', 'description' => 'update: settings to merge.'],
                        'element' => $element_schema,
                        'position' => ['type' => 'string', 'enum' => ['before', 'after', 'inside_start', 'inside_end']],
                        'to' => ['type' => 'string', 'description' => 'move: the reference element.'],
                    ],
                    'required' => ['op'],
                ],
            ],
            'convert' => ['type' => 'boolean', 'default' => false, 'description' => 'Start an Elementor layout on a page not built with Elementor.'],
        ],
        'required' => ['id', 'operations'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Elementor::find((int) $in['id'], 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            if (is_wp_error($document = Elementor::document($post->ID))) {
                return $document;
            }
            $convert = false;
            $source = Elementor::editing($post);
            $elements = Elementor::elements($source->ID);
            if (!Elementor::is_built($source->ID)) {
                if (empty($in['convert'])) {
                    return new WP_Error('not_elementor', 'This page is not built with Elementor. Edit it with content_update or blocks_edit, or pass convert: true to start an Elementor layout (its current content goes into a Text Editor widget).', ['status' => 400]);
                }
                $convert = true;
                $elements = [];
                if (trim($source->post_content) !== '') {
                    $ids = [];
                    $widget = Elementor::build(['widget' => 'text-editor', 'settings' => ['editor' => $source->post_content]], $ids);
                    if (is_wp_error($widget)) {
                        return $widget;
                    }
                    $elements = [Elementor::wrap($widget, $ids)];
                }
            }
            $result = Elementor::apply($elements, array_values((array) $in['operations']));
            if (is_wp_error($result)) {
                return $result;
            }
            $count = count((array) $in['operations']);
            $saved = Elementor::save($post, $result['elements'], sprintf('Edited the Elementor layout of "%s" (%d operation%s)', $post->post_title, $count, $count === 1 ? '' : 's'), $convert);
            if (is_wp_error($saved)) {
                return $saved;
            }
            return [
                'id' => $post->ID,
                'saved_to' => $saved['saved_to'],
                'notices' => $saved['notices'],
                'inserted' => $result['inserted'],
                'elements' => Elementor::outline(Elementor::elements($saved['saved_to']), 3),
            ];
        },
    ],

    'elementor-widget-schema' => [
        'label' => 'Elementor widgets and their settings',
        'description' => 'Without widget: the widgets and layout elements this site has (name, title, whether atomic). With widget (e.g. "heading", "button", "image", "container", "e-heading"): the settings it takes. For classic widgets, each control\'s name, type, label, default, options and the condition under which it shows, by tab (content, style, advanced); responsive controls also accept name_tablet and name_mobile. For atomic e-* elements, the JSON schema of each typed prop.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => [
            'widget' => ['type' => 'string'],
            'tab' => ['type' => 'string', 'enum' => ['content', 'style', 'advanced', 'all'], 'default' => 'content'],
            'search' => ['type' => 'string', 'description' => 'Filter the list by name or title.'],
        ],
        'execute' => static function (array $in): array|WP_Error {
            if (!Elementor::active()) {
                return new WP_Error('elementor_inactive', 'Elementor is not active on this site.', ['status' => 400]);
            }
            $name = (string) ($in['widget'] ?? '');
            if ($name === '') {
                $search = strtolower((string) ($in['search'] ?? ''));
                $widgets = [];
                foreach ((array) \Elementor\Plugin::$instance->widgets_manager->get_widget_types() as $widget_name => $type) {
                    $widget_name = (string) $widget_name;
                    $title = wp_strip_all_tags((string) $type->get_title());
                    if ($search === '' ? str_starts_with($widget_name, 'wp-widget-') : (!str_contains(strtolower($widget_name . ' ' . $title), $search))) {
                        continue;
                    }
                    $widgets[] = array_filter([
                        'name' => $widget_name,
                        'title' => $title,
                        'atomic' => Elementor::is_atomic($widget_name) ?: null,
                        'categories' => array_values((array) $type->get_categories()) ?: null,
                    ], static fn ($v) => $v !== null);
                }
                $layout = [];
                foreach ((array) \Elementor\Plugin::$instance->elements_manager->get_element_types() as $el_name => $type) {
                    $layout[] = ['name' => (string) $el_name, 'title' => wp_strip_all_tags((string) $type->get_title())];
                }
                return [
                    'layout_elements' => $layout,
                    'widgets' => $widgets,
                    'note' => $search === '' ? 'WordPress widgets (wp-widget-*) are left out; search to include them.' : '',
                ];
            }
            $type = Elementor::widget_type($name);
            $kind = 'widget';
            if ($type === null) {
                $type = Elementor::element_type($name);
                $kind = 'element';
            }
            if ($type === null) {
                return new WP_Error('unknown_widget', sprintf('There is no widget or element "%s" on this site; call without widget to list them.', $name), ['status' => 404]);
            }
            $props = Elementor::props_schema($type);
            if ($props !== null) {
                return [
                    'name' => $name,
                    'kind' => $kind,
                    'atomic' => true,
                    'title' => wp_strip_all_tags((string) $type->get_title()),
                    'props' => Elementor::props($props),
                    'note' => 'Settings are typed props, e.g. "title": {"$$type": "string", "value": "Hello"}. Plain strings, numbers and booleans are wrapped for you.',
                ];
            }
            $controls = Elementor::controls($type, (string) $in['tab']);
            return [
                'name' => $name,
                'kind' => $kind,
                'atomic' => false,
                'title' => wp_strip_all_tags((string) $type->get_title()),
                'tab' => $in['tab'],
                'controls' => $controls,
                'note' => 'Set settings by control name. Sizes are objects like {"unit": "px", "size": 24}; links {"url": "…", "is_external": "on"}; images {"id": 12, "url": "…"}. Global colors and fonts go in "__globals__" (see elementor_kit_get).',
            ];
        },
    ],

    'elementor-templates-list' => [
        'label' => 'Elementor templates',
        'description' => 'The templates saved in Elementor\'s library (pages, sections, containers, and with Elementor Pro headers, footers, popups…), with their type and size. Read one with elementor_get, put one into a page with elementor_template_apply.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => [
            'type' => ['type' => 'string', 'description' => 'Only this template type (page, section, container, header…).'],
            'search' => ['type' => 'string'],
        ] + Schema::paging(20, 100),
        'execute' => static function (array $in): array|WP_Error {
            if (!Elementor::active()) {
                return new WP_Error('elementor_inactive', 'Elementor is not active on this site.', ['status' => 400]);
            }
            $meta = !empty($in['type'])
                ? [['key' => Elementor::TYPE, 'value' => (string) $in['type']]]
                : [['key' => Elementor::TYPE, 'value' => 'kit', 'compare' => '!=']];
            $query = new WP_Query([
                'post_type' => 'elementor_library',
                'post_status' => ['publish', 'private', 'draft'],
                'posts_per_page' => (int) $in['per_page'],
                'paged' => (int) $in['page'],
                's' => (string) ($in['search'] ?? ''),
                'orderby' => 'modified',
                'order' => 'DESC',
                'meta_query' => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery
            ]);
            $items = [];
            foreach ($query->posts as $template) {
                if (!$template instanceof WP_Post || !current_user_can('read_post', $template->ID)) {
                    continue;
                }
                $elements = Elementor::elements($template->ID);
                $items[] = [
                    'id' => $template->ID,
                    'title' => $template->post_title,
                    'type' => (string) get_post_meta($template->ID, Elementor::TYPE, true),
                    'status' => $template->post_status,
                    'modified' => mysql_to_rfc3339($template->post_modified),
                    'elements' => count(Elementor::ids($elements)),
                ];
            }
            return ['items' => $items, 'total' => (int) $query->found_posts];
        },
    ],

    'elementor-template-apply' => [
        'label' => 'Insert an Elementor template',
        'description' => 'Puts a copy of a saved Elementor template (from elementor_templates_list) into an Elementor page: at the bottom (default) or top of the page, before/after an element id, or replacing the whole layout (replace: true). The copy gets new element ids. One save, undoable.',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => $can_post('edit_post', $in['id'] ?? null, 'edit_posts') && $can_post('read_post', $in['template'] ?? null, 'edit_posts'),
        'input' => [
            'id' => Schema::id('page'),
            'template' => Schema::id('template'),
            'element' => ['type' => 'string', 'description' => 'Reference element id for before/after/inside_*.'],
            'position' => ['type' => 'string', 'enum' => ['before', 'after', 'inside_start', 'inside_end'], 'default' => 'inside_end'],
            'replace' => ['type' => 'boolean', 'default' => false],
        ],
        'required' => ['id', 'template'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Elementor::find((int) $in['id'], 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $template = get_post((int) $in['template']);
            if (!$template instanceof WP_Post || $template->post_type !== 'elementor_library' || get_post_meta($template->ID, Elementor::TYPE, true) === 'kit') {
                return new WP_Error('not_found', sprintf('No Elementor template with id %d.', (int) $in['template']), ['status' => 404]);
            }
            if (!current_user_can('read_post', $template->ID)) {
                return new WP_Error('forbidden', 'Your account cannot read that template.', ['status' => 403]);
            }
            $source = Elementor::editing($post);
            if (!Elementor::is_built($source->ID) && empty($in['replace'])) {
                return new WP_Error('not_elementor', 'This page is not built with Elementor: pass replace: true to make the template its layout.', ['status' => 400]);
            }
            $elements = empty($in['replace']) ? Elementor::elements($source->ID) : [];
            $ids = Elementor::ids($elements);
            $copies = [];
            foreach (Elementor::elements($template->ID) as $element) {
                $copies[] = Elementor::reid($element, $ids);
            }
            if ($copies === []) {
                return new WP_Error('empty_template', 'That template has no elements.', ['status' => 400]);
            }
            $position = empty($in['replace']) ? (string) $in['position'] : 'inside_end';
            $ref = empty($in['replace']) && !empty($in['element']) ? (string) $in['element'] : '';
            $inserted = [];
            foreach ($copies as $n => $copy) {
                $at = $position;
                $ref_id = $ref;
                if ($n > 0 && in_array($position, ['after', 'inside_start'], true)) {
                    // Keep the template's order: each next element goes after the previous one.
                    $at = 'after';
                    $ref_id = $inserted[$n - 1];
                }
                $path = $ref_id === '' ? null : Elementor::locate($elements, $ref_id);
                if ($ref_id !== '' && $path === null) {
                    return new WP_Error('not_found', sprintf('No element with id "%s" on this page.', $ref_id), ['status' => 404]);
                }
                $placed = Elementor::place($elements, $copy, $path, $at, $ids);
                if (is_wp_error($placed)) {
                    return $placed;
                }
                $elements = $placed;
                $inserted[] = (string) $copy['id'];
            }
            $saved = Elementor::save($post, $elements, sprintf('Inserted template "%s" into "%s"', $template->post_title, $post->post_title), !Elementor::is_built($source->ID));
            if (is_wp_error($saved)) {
                return $saved;
            }
            return [
                'id' => $post->ID,
                'saved_to' => $saved['saved_to'],
                'notices' => $saved['notices'],
                'inserted' => $inserted,
                'elements' => Elementor::outline(Elementor::elements($saved['saved_to']), 2),
            ];
        },
    ],

    'elementor-kit-get' => [
        'label' => 'Elementor global colors and fonts',
        'description' => 'The site kit\'s global colors and typography (system: primary, secondary, text, accent; plus custom ones), with their ids, and how a widget setting points at them through __globals__.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => [],
        'execute' => static function (): array|WP_Error {
            $kit = Elementor::kit();
            return is_wp_error($kit) ? $kit : Elementor::kit_summary($kit);
        },
    ],

    'elementor-kit-update' => [
        'label' => 'Update Elementor global colors and fonts',
        'description' => 'Changes the site kit\'s global colors and typography; every page using them follows. Rows are matched by id (primary, secondary, text, accent, or a custom id from elementor_kit_get): given fields change, the rest stay. A row without id adds a custom color/font (title required); remove: true deletes a custom one. Typography fields: font_family, font_weight, font_style, text_transform, text_decoration, font_size ("18px", "1.2rem"), line_height ("1.5" means em), letter_spacing, word_spacing.',
        'scope' => 'site:manage',
        'capability' => 'edit_theme_options',
        'input' => [
            'colors' => [
                'type' => 'array',
                'maxItems' => 50,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'color' => ['type' => 'string', 'description' => '#RRGGBB, #RRGGBBAA or rgba(…).'],
                        'remove' => ['type' => 'boolean'],
                    ],
                ],
            ],
            'typography' => [
                'type' => 'array',
                'maxItems' => 50,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'font_family' => ['type' => 'string'],
                        'font_weight' => ['type' => 'string'],
                        'font_style' => ['type' => 'string'],
                        'text_transform' => ['type' => 'string'],
                        'text_decoration' => ['type' => 'string'],
                        'font_size' => ['type' => ['string', 'number']],
                        'line_height' => ['type' => ['string', 'number']],
                        'letter_spacing' => ['type' => ['string', 'number']],
                        'word_spacing' => ['type' => ['string', 'number']],
                        'remove' => ['type' => 'boolean'],
                    ],
                ],
            ],
        ],
        'execute' => static function (array $in): array|WP_Error {
            $kit = Elementor::kit();
            if (is_wp_error($kit)) {
                return $kit;
            }
            $kit_id = (int) $kit->get_main_id();
            $settings = get_post_meta($kit_id, Elementor::SETTINGS, true);
            $settings = is_array($settings) ? $settings : [];
            $system_ids = ['primary', 'secondary', 'text', 'accent'];
            $ids = [];
            foreach (['system_colors', 'custom_colors', 'system_typography', 'custom_typography'] as $key) {
                $rows = $kit->get_settings($key);
                $settings[$key] = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
                foreach ($settings[$key] as $row) {
                    $ids[(string) ($row['_id'] ?? '')] = true;
                }
            }

            $apply = static function (string $kind, array $changes, callable $fill) use (&$settings, $system_ids, &$ids): ?WP_Error {
                foreach ($changes as $n => $change) {
                    $label = sprintf('%s %d', $kind === 'colors' ? 'Color' : 'Typography', $n + 1);
                    $id = isset($change['id']) ? (string) $change['id'] : '';
                    $list = in_array($id, $system_ids, true) ? 'system_' . $kind : 'custom_' . $kind;
                    $index = null;
                    foreach ($settings[$list] as $i => $row) {
                        if ($id !== '' && (string) ($row['_id'] ?? '') === $id) {
                            $index = $i;
                        }
                    }
                    if (!empty($change['remove'])) {
                        if ($list === 'system_' . $kind) {
                            return new WP_Error('invalid_change', sprintf('%s: system entries cannot be removed, only changed.', $label));
                        }
                        if ($index === null) {
                            return new WP_Error('not_found', sprintf('%s: no custom entry with id "%s".', $label, $id));
                        }
                        unset($settings[$list][$index]);
                        $settings[$list] = array_values($settings[$list]);
                        continue;
                    }
                    if ($id !== '' && $index === null) {
                        return new WP_Error('not_found', sprintf('%s: no entry with id "%s" (leave id out to add one).', $label, $id));
                    }
                    if ($index === null) {
                        if (empty($change['title'])) {
                            return new WP_Error('invalid_change', sprintf('%s: a new entry needs a title.', $label));
                        }
                        $row = ['_id' => Elementor::new_id($ids), 'title' => ''];
                    } else {
                        $row = $settings[$list][$index];
                    }
                    if (isset($change['title'])) {
                        $row['title'] = sanitize_text_field((string) $change['title']);
                    }
                    $row = $fill($row, $change, $label);
                    if (is_wp_error($row)) {
                        return $row;
                    }
                    if ($index === null) {
                        $settings[$list][] = $row;
                    } else {
                        $settings[$list][$index] = $row;
                    }
                }
                return null;
            };

            $error = $apply('colors', (array) ($in['colors'] ?? []), static function (array $row, array $change, string $label): array|WP_Error {
                if (!isset($change['color'])) {
                    return isset($row['color']) ? $row : new WP_Error('invalid_change', sprintf('%s: a new color needs color.', $label));
                }
                $color = trim((string) $change['color']);
                if (!preg_match('/^(#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|(rgb|rgba|hsl|hsla)\([0-9.,%\s\/]+\))$/i', $color)) {
                    return new WP_Error('invalid_color', sprintf('%s: "%s" is not a color (use #RRGGBB or rgba(…)).', $label, $color));
                }
                $row['color'] = $color;
                return $row;
            });
            if ($error === null) {
                $error = $apply('typography', (array) ($in['typography'] ?? []), static fn (array $row, array $change): array => Elementor::typography_in($change, $row));
            }
            if ($error !== null) {
                return new WP_Error($error->get_error_code(), $error->get_error_message(), ['status' => 400]);
            }
            $saved = Elementor::save_kit($kit, $settings, 'Updated the Elementor global colors and fonts');
            if (is_wp_error($saved)) {
                return $saved;
            }
            $fresh = Elementor::kit();
            return is_wp_error($fresh) ? $fresh : Elementor::kit_summary($fresh);
        },
    ],
];

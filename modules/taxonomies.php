<?php

/**
 * Categories, tags and custom taxonomies: list, create, rename, delete terms. Terms are
 * assigned to content with content_update's terms field.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;

$taxonomy = static function (string $name): WP_Taxonomy|WP_Error {
    $tax = get_taxonomy($name);
    if (!$tax || !$tax->show_ui || in_array($name, ['nav_menu', 'language', 'post_translations', 'term_language', 'term_translations', 'wp_theme', 'wp_template_part_area'], true)) {
        return new WP_Error('invalid_taxonomy', sprintf('Unknown taxonomy "%s". See taxonomies_list.', $name), ['status' => 400]);
    }
    return $tax;
};

$term_out = static function (WP_Term $term): array {
    return array_filter([
        'id' => $term->term_id,
        'taxonomy' => $term->taxonomy,
        'name' => html_entity_decode($term->name, ENT_QUOTES, 'UTF-8'),
        'slug' => $term->slug,
        'description' => $term->description,
        'parent' => $term->parent,
        'count' => $term->count,
        'link' => get_term_link($term),
    ], static fn ($v) => $v !== '' && $v !== null && !is_wp_error($v));
};

return [
    'taxonomies-list' => [
        'label' => 'List taxonomies',
        'description' => 'The ways content is grouped on this site (categories, tags, product categories…): name, whether hierarchical, which content types use it, how many terms.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'read',
        'execute' => static function (array $in) use ($taxonomy): array {
            $out = [];
            foreach (get_taxonomies(['show_ui' => true], 'objects') as $tax) {
                if (is_wp_error($taxonomy($tax->name))) {
                    continue;
                }
                $out[] = [
                    'taxonomy' => $tax->name,
                    'label' => $tax->labels->name,
                    'hierarchical' => $tax->hierarchical,
                    'post_types' => array_values((array) $tax->object_type),
                    'terms' => (int) wp_count_terms(['taxonomy' => $tax->name, 'hide_empty' => false]),
                ];
            }
            return ['taxonomies' => $out];
        },
    ],

    'terms-list' => [
        'label' => 'List terms',
        'description' => 'The terms of one taxonomy (e.g. all categories), with ids, slugs, parents and how many items use each.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'read',
        'input' => [
            'taxonomy' => ['type' => 'string', 'default' => 'category'],
            'search' => ['type' => 'string'],
            'parent' => ['type' => 'integer', 'minimum' => 0],
            'hide_empty' => ['type' => 'boolean', 'default' => false],
            'orderby' => ['type' => 'string', 'enum' => ['name', 'count', 'id', 'slug'], 'default' => 'name'],
        ] + Schema::paging(50, 200),
        'execute' => static function (array $in) use ($taxonomy, $term_out): array|WP_Error {
            $tax = $taxonomy((string) $in['taxonomy']);
            if (is_wp_error($tax)) {
                return $tax;
            }
            $args = [
                'taxonomy' => $tax->name,
                'hide_empty' => (bool) $in['hide_empty'],
                'number' => $in['per_page'],
                'offset' => ($in['page'] - 1) * $in['per_page'],
                'orderby' => $in['orderby'] === 'id' ? 'term_id' : $in['orderby'],
                'order' => $in['orderby'] === 'count' ? 'DESC' : 'ASC',
            ];
            if (!empty($in['search'])) {
                $args['search'] = $in['search'];
            }
            if (isset($in['parent'])) {
                $args['parent'] = $in['parent'];
            }
            $terms = get_terms($args);
            if (is_wp_error($terms)) {
                return $terms;
            }
            $total = (int) wp_count_terms(array_diff_key($args, array_flip(['number', 'offset'])));
            return ['items' => array_map($term_out, $terms), 'total' => $total, 'page' => $in['page']];
        },
    ],

    'term-create' => [
        'label' => 'Create a term',
        'description' => 'Adds a category, tag or other term.',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => ($t = get_taxonomy((string) ($in['taxonomy'] ?? 'category'))) ? current_user_can($t->cap->edit_terms) : current_user_can('manage_categories'),
        'input' => [
            'taxonomy' => ['type' => 'string', 'default' => 'category'],
            'name' => ['type' => 'string', 'minLength' => 1],
            'slug' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'parent' => ['type' => 'integer', 'minimum' => 0],
        ],
        'required' => ['name'],
        'execute' => static function (array $in) use ($taxonomy, $term_out): array|WP_Error {
            $tax = $taxonomy((string) $in['taxonomy']);
            if (is_wp_error($tax)) {
                return $tax;
            }
            $created = wp_insert_term((string) $in['name'], $tax->name, array_filter([
                'slug' => $in['slug'] ?? null,
                'description' => $in['description'] ?? null,
                'parent' => $in['parent'] ?? null,
            ], static fn ($v) => $v !== null));
            if (is_wp_error($created)) {
                return $created;
            }
            $id = (int) $created['term_id'];
            ChangeSet::record('term', $id, null, Snapshot::term($id), 'Created ' . $tax->labels->singular_name . ' "' . $in['name'] . '"');
            return $term_out(get_term($id));
        },
    ],

    'term-update' => [
        'label' => 'Update a term',
        'description' => 'Renames a term or changes its slug, description or parent.',
        'scope' => 'content:write',
        'idempotent' => true,
        'capability' => static fn (array $in): bool => empty($in['id']) || !get_term((int) $in['id']) ? current_user_can('manage_categories') : current_user_can('edit_term', (int) $in['id']),
        'input' => [
            'id' => Schema::id('term'),
            'name' => ['type' => 'string'],
            'slug' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'parent' => ['type' => 'integer', 'minimum' => 0],
        ],
        'required' => ['id'],
        'execute' => static function (array $in) use ($term_out): array|WP_Error {
            $term = get_term((int) $in['id']);
            if (!$term instanceof WP_Term) {
                return new WP_Error('not_found', 'No term with that id.', ['status' => 404]);
            }
            $before = Snapshot::term($term->term_id);
            $updated = wp_update_term($term->term_id, $term->taxonomy, array_intersect_key($in, array_flip(['name', 'slug', 'description', 'parent'])));
            if (is_wp_error($updated)) {
                return $updated;
            }
            ChangeSet::record('term', $term->term_id, $before, Snapshot::term($term->term_id), 'Updated term "' . $term->name . '"');
            return $term_out(get_term($term->term_id));
        },
    ],

    'term-delete' => [
        'label' => 'Delete a term',
        'description' => 'Deletes a term. Content keeps existing; it just loses the term (posts left with no category get the default one).',
        'scope' => 'content:write',
        'destructive' => true,
        'capability' => static fn (array $in): bool => empty($in['id']) || !get_term((int) $in['id']) ? current_user_can('manage_categories') : current_user_can('delete_term', (int) $in['id']),
        'input' => ['id' => Schema::id('term')],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $term = get_term((int) $in['id']);
            if (!$term instanceof WP_Term) {
                return new WP_Error('not_found', 'No term with that id.', ['status' => 404]);
            }
            $before = Snapshot::term($term->term_id);
            $deleted = wp_delete_term($term->term_id, $term->taxonomy);
            if (is_wp_error($deleted)) {
                return $deleted;
            }
            if ($deleted === false || $deleted === 0) {
                return new WP_Error('delete_failed', 'This term cannot be deleted (it may be the default category).', ['status' => 400]);
            }
            ChangeSet::record('term', $term->term_id, $before, null, 'Deleted term "' . $term->name . '"');
            return ['deleted' => true, 'id' => $term->term_id, 'name' => $term->name];
        },
    ],
];

<?php

/**
 * Advanced Custom Fields: field groups, and the values of posts, terms, users and options
 * pages, validated the way ACF validates its own forms.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Connection;
use Concierge\Integrations\Acf;
use Concierge\Policy\Guard;

$object_input = [
    'post_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A post, page or other item.'],
    'term_id' => ['type' => 'integer', 'minimum' => 1],
    'user_id' => ['type' => 'integer', 'minimum' => 1],
    'options_page' => ['type' => 'string', 'description' => '"options" for the default options page, or an options page\'s slug (ACF Pro).'],
];

return [
    'acf-field-groups' => [
        'label' => 'List custom field groups',
        'description' => 'ACF field groups with where they appear and each field\'s name, type, choices, sub-fields and the value format it expects. Pass an object (post_id, term_id, user_id or options_page) to get only the groups that apply to it.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => $object_input,
        'execute' => static function (array $in): array|WP_Error {
            $has_object = array_filter(array_intersect_key($in, ['post_id' => 1, 'term_id' => 1, 'user_id' => 1, 'options_page' => 1]));
            if ($has_object) {
                $id = Acf::object_id($in, false);
                if (is_wp_error($id)) {
                    return $id;
                }
                $groups = Acf::groups_for($id);
            } else {
                $groups = acf_get_field_groups();
            }
            $out = [];
            foreach ($groups as $group) {
                $rules = [];
                foreach ((array) ($group['location'] ?? []) as $or) {
                    $rules[] = implode(' and ', array_map(static fn ($r) => "{$r['param']} {$r['operator']} {$r['value']}", (array) $or));
                }
                $out[] = [
                    'key' => $group['key'],
                    'title' => $group['title'],
                    'active' => (bool) ($group['active'] ?? true),
                    'shown_where' => $rules,
                    'fields' => array_map([Acf::class, 'describe'], acf_get_fields($group) ?: []),
                ];
            }
            return ['groups' => $out];
        },
    ],

    'acf-fields-get' => [
        'label' => 'Get custom field values',
        'description' => 'The ACF values of one object: a post (post_id), term, user or options page. Values are raw (ids for images and relations, rows for repeaters) so they can be edited and sent back to acf_fields_update.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => $object_input,
        'execute' => static function (array $in): array|WP_Error {
            $id = Acf::object_id($in, false);
            return is_wp_error($id) ? $id : ['object' => $id, 'fields' => Acf::values($id)];
        },
    ],

    'acf-fields-update' => [
        'label' => 'Update custom fields',
        'description' => 'Sets ACF values on a post, term, user or options page, by field name: {"subtitle": "…", "price": 12, "gallery": [10, 11]}. Values are validated first (required, choices, numbers, emails…); nothing is saved if one fails. Repeater and group rows use sub-field names. Read the field groups for the expected formats.',
        'scope' => 'content:write',
        'capability' => 'edit_posts',
        'idempotent' => true,
        'input' => $object_input + ['values' => ['type' => 'object', 'minProperties' => 1]],
        'required' => ['values'],
        'execute' => static function (array $in): array|WP_Error {
            $id = Acf::object_id($in, true);
            if (is_wp_error($id)) {
                return $id;
            }
            if (!empty($in['options_page'])) {
                $connection = Connection::current();
                if ($connection !== null && !$connection->allows('site:manage')) {
                    return new WP_Error('insufficient_scope', 'Options pages are site settings: they need the site:manage permission.', ['status' => 403]);
                }
            }
            if (!empty($in['post_id'])) {
                $post = get_post((int) $in['post_id']);
                $writable = Guard::writable($post);
                if (is_wp_error($writable)) {
                    return $writable;
                }
                if (Guard::draft_only() && $post->post_status === 'publish') {
                    return new WP_Error('concierge_draft_only', 'This site only lets AI change drafts: the custom fields of published content cannot be changed.', ['status' => 403]);
                }
            }
            return Acf::update($id, (array) $in['values']);
        },
    ],
];

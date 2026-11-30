<?php

/**
 * Content: posts, pages and custom post types.
 *
 * Every write goes through Posts::save (capabilities per post, protected content,
 * draft-only, change log). Reads return Markdown by default: small, and what models write.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;
use Concierge\Content\Duplicator;
use Concierge\Content\Meta;
use Concierge\Content\Posts;
use Concierge\Policy\Guard;

// Per-item capability checks: an id that does not exist passes here and the tool answers
// "not found", which is more useful to an AI than "forbidden".
$can_post = static fn (string $cap, mixed $id, string $general): bool => empty($id) || !get_post((int) $id)
    ? current_user_can($general)
    : current_user_can($cap, (int) $id);

$can_edit = static function (array $input) use ($can_post): bool {
    return $can_post('edit_post', $input['id'] ?? null, 'edit_posts') || (empty($input['id']) && current_user_can('edit_pages'));
};

return [
    'content-list' => [
        'label' => 'List content',
        'description' => 'Lists posts, pages or any content type, newest first, with filters. Returns summaries (id, title, status, link, dates); read one item with content_get.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'read',
        'input' => [
            'type' => ['type' => 'string', 'default' => 'post', 'description' => 'Post type (post, page, product… see site_info), or "any".'],
            'status' => ['type' => 'string', 'default' => 'any', 'description' => 'publish, draft, pending, future, private, trash, or any (all but trash).'],
            'search' => ['type' => 'string'],
            'author' => ['type' => 'integer'],
            'parent' => ['type' => 'integer', 'description' => 'Only children of this page (0 for top level).'],
            'terms' => ['type' => 'object', 'description' => 'Per taxonomy, term names, slugs or ids that must match, e.g. {"category":["news"]}.'],
            'after' => ['type' => 'string', 'description' => 'Published after this date (ISO 8601).'],
            'before' => ['type' => 'string', 'description' => 'Published before this date (ISO 8601).'],
            'modified_after' => ['type' => 'string', 'description' => 'Changed after this date (ISO 8601).'],
            'language' => ['type' => 'string', 'description' => 'Language code (Polylang or WPML).'],
            'orderby' => ['type' => 'string', 'enum' => ['date', 'modified', 'title', 'menu_order', 'id', 'relevance'], 'default' => 'date'],
            'order' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'desc'],
        ] + Schema::paging(),
        'execute' => static function (array $in): array|WP_Error {
            $types = Posts::types();
            $type = $in['type'] === 'any' ? array_keys($types) : $in['type'];
            if (is_string($type)) {
                $check = Posts::type_or_error($type);
                if (is_wp_error($check)) {
                    return $check;
                }
            }
            $status = $in['status'] === 'any' ? ['publish', 'draft', 'pending', 'future', 'private'] : $in['status'];
            $args = [
                'post_type' => $type,
                'post_status' => $status,
                'posts_per_page' => $in['per_page'],
                'paged' => $in['page'],
                'orderby' => $in['orderby'] === 'id' ? 'ID' : $in['orderby'],
                'order' => strtoupper($in['order']),
                'ignore_sticky_posts' => true,
                'perm' => 'readable',
                'suppress_filters' => false,
            ];
            if (!empty($in['search'])) {
                $args['s'] = $in['search'];
            }
            if (!empty($in['author'])) {
                $args['author'] = $in['author'];
            }
            if (isset($in['parent'])) {
                $args['post_parent'] = $in['parent'];
            }
            if (!empty($in['terms']) && is_array($in['terms'])) {
                $tax_query = ['relation' => 'AND'];
                foreach ($in['terms'] as $taxonomy => $values) {
                    $values = (array) $values;
                    $numeric = array_filter($values, static fn ($v) => is_int($v) || ctype_digit((string) $v));
                    $tax_query[] = [
                        'taxonomy' => (string) $taxonomy,
                        'field' => count($numeric) === count($values) ? 'term_id' : 'slug',
                        'terms' => count($numeric) === count($values) ? array_map('intval', $values) : array_map('sanitize_title', $values),
                    ];
                }
                $args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery
            }
            $date_query = [];
            if (!empty($in['after'])) {
                $date_query[] = ['after' => $in['after'], 'inclusive' => true];
            }
            if (!empty($in['before'])) {
                $date_query[] = ['before' => $in['before'], 'inclusive' => true];
            }
            if (!empty($in['modified_after'])) {
                $date_query[] = ['column' => 'post_modified_gmt', 'after' => $in['modified_after']];
            }
            if ($date_query) {
                $args['date_query'] = $date_query;
            }
            if (!empty($in['language'])) {
                $args['lang'] = $in['language'];
            } elseif (function_exists('pll_languages_list')) {
                $args['lang'] = '';
            }
            $query = new WP_Query($args);
            return [
                'items' => array_map([Posts::class, 'summary'], $query->posts),
                'total' => (int) $query->found_posts,
                'page' => (int) $in['page'],
                'pages' => (int) $query->max_num_pages,
            ];
        },
    ],

    'content-get' => [
        'label' => 'Read content',
        'description' => 'One post, page or other item: title, status, terms, featured image, excerpt and the body (Markdown by default). Add include ["meta"] for custom fields, ["revisions"] for the revision count; SEO, ACF and language data appear when those plugins are active.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => static fn (array $in): bool => $can_post('read_post', $in['id'] ?? null, 'read'),
        'input' => [
            'id' => Schema::id(),
            'format' => Schema::format_out(),
            'include' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['meta', 'revisions', 'seo', 'acf', 'translations']], 'default' => []],
        ],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'read_post');
            if (is_wp_error($post)) {
                return $post;
            }
            ChangeSet::touch('post', $post->ID);
            return Posts::full($post, $in['format'], (array) $in['include']);
        },
    ],

    'content-create' => [
        'label' => 'Create content',
        'description' => 'Creates a post, page or other item. Write the body in Markdown (headings, lists, tables, images, links) or block markup. Saved as a draft unless you set status; ask the person before publishing.',
        'scope' => 'content:write',
        'capability' => $can_edit,
        'input' => ['type' => ['type' => 'string', 'default' => 'post', 'description' => 'Post type: post, page, or a custom type from site_info.']] + Schema::post_fields(),
        'required' => ['title'],
        'execute' => static fn (array $in): array|WP_Error => Posts::save($in),
    ],

    'content-update' => [
        'label' => 'Update content',
        'description' => 'Changes an existing item: only the fields you pass. content_mode "append"/"prepend" adds to the body instead of replacing it. To change one part of a long page, prefer blocks_edit.',
        'scope' => 'content:write',
        'capability' => $can_edit,
        'input' => [
            'id' => Schema::id(),
            'content_mode' => ['type' => 'string', 'enum' => ['replace', 'append', 'prepend'], 'default' => 'replace'],
        ] + Schema::post_fields(),
        'required' => ['id'],
        'idempotent' => true,
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            return Posts::save($in, $post);
        },
    ],

    'content-delete' => [
        'label' => 'Delete content',
        'description' => 'Moves an item to the trash (restorable with content_restore). force: true deletes it permanently, which cannot be undone.',
        'scope' => 'content:write',
        'destructive' => true,
        'capability' => static fn (array $in): bool => $can_post('delete_post', $in['id'] ?? null, 'delete_posts'),
        'input' => [
            'id' => Schema::id(),
            'force' => ['type' => 'boolean', 'default' => false],
        ],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'delete_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $writable = Guard::writable($post);
            if (is_wp_error($writable)) {
                return $writable;
            }
            if (Guard::draft_only() && $post->post_status === 'publish') {
                return new WP_Error('concierge_draft_only', 'This site does not let AI remove published content. Ask a person to do it.', ['status' => 403]);
            }
            $before = Snapshot::post($post->ID);
            if ($in['force']) {
                $title = $post->post_title;
                if (!wp_delete_post($post->ID, true)) {
                    return new WP_Error('delete_failed', 'WordPress could not delete it.');
                }
                ChangeSet::record('post', $post->ID, $before, null, 'Deleted permanently "' . $title . '"');
                return ['deleted' => true, 'id' => $post->ID, 'permanent' => true];
            }
            if (!wp_trash_post($post->ID)) {
                return new WP_Error('delete_failed', 'WordPress could not move it to the trash.');
            }
            ChangeSet::record('post', $post->ID, $before, Snapshot::post($post->ID), 'Trashed "' . $post->post_title . '"');
            return ['deleted' => true, 'id' => $post->ID, 'permanent' => false, 'restore_with' => 'content_restore'];
        },
    ],

    'content-restore' => [
        'label' => 'Restore from trash',
        'description' => 'Takes an item out of the trash, back to the status it had.',
        'scope' => 'content:write',
        'idempotent' => true,
        'capability' => static fn (array $in): bool => $can_post('delete_post', $in['id'] ?? null, 'delete_posts'),
        'input' => ['id' => Schema::id()],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'delete_post');
            if (is_wp_error($post)) {
                return $post;
            }
            if ($post->post_status !== 'trash') {
                return new WP_Error('not_in_trash', 'It is not in the trash.', ['status' => 400]);
            }
            $writable = Guard::writable($post);
            if (is_wp_error($writable)) {
                return $writable;
            }
            if (Guard::draft_only() && get_post_meta($post->ID, '_wp_trash_meta_status', true) === 'publish') {
                return new WP_Error('concierge_draft_only', 'This site only lets AI work on drafts: restoring this would publish it again. Ask a person to restore it.', ['status' => 403]);
            }
            $before = Snapshot::post($post->ID);
            wp_untrash_post($post->ID);
            ChangeSet::record('post', $post->ID, $before, Snapshot::post($post->ID), 'Restored "' . $post->post_title . '"');
            return Posts::summary(get_post($post->ID));
        },
    ],

    'content-duplicate' => [
        'label' => 'Duplicate content',
        'description' => 'Copies an item (content, terms, custom fields, featured image, page-builder data) into a new draft.',
        'scope' => 'content:write',
        'capability' => $can_edit,
        'input' => [
            'id' => Schema::id(),
            'title' => ['type' => 'string', 'description' => 'Title of the copy (default: "<title> (copy)").'],
            'status' => ['type' => 'string', 'enum' => ['draft', 'pending'], 'default' => 'draft'],
        ],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'read_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $args = ['status' => $in['status']];
            if (!empty($in['title'])) {
                $args['title'] = $in['title'];
            }
            $id = Duplicator::duplicate($post, $args);
            return is_wp_error($id) ? $id : Posts::summary(get_post($id)) + ['edit_link' => get_edit_post_link($id, 'raw')];
        },
    ],

    'content-revisions' => [
        'label' => 'List revisions',
        'description' => 'The saved revisions of an item, newest first, with who made them and when. Restore one with content_revision_restore.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => static fn (array $in): bool => $can_post('edit_post', $in['id'] ?? null, 'edit_posts'),
        'input' => ['id' => Schema::id(), 'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10]],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $items = [];
            foreach (array_slice(wp_get_post_revisions($post->ID), 0, $in['per_page']) as $revision) {
                $author = get_userdata((int) $revision->post_author);
                $items[] = [
                    'revision_id' => $revision->ID,
                    'date' => Posts::date($revision->post_modified_gmt, $revision->post_modified),
                    'author' => $author ? $author->display_name : '',
                    'title' => $revision->post_title,
                    'autosave' => wp_is_post_autosave($revision) !== false,
                    'chars' => mb_strlen($revision->post_content),
                ];
            }
            return ['id' => $post->ID, 'revisions' => $items];
        },
    ],

    'content-revision-restore' => [
        'label' => 'Restore a revision',
        'description' => 'Puts an item back to one of its revisions (title, content, excerpt). The current version stays in the revisions.',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => current_user_can('edit_posts'),
        'input' => ['revision_id' => ['type' => 'integer', 'minimum' => 1]],
        'required' => ['revision_id'],
        'execute' => static function (array $in): array|WP_Error {
            $revision_id = (int) $in['revision_id'];
            $revision = wp_get_post_revision($revision_id);
            if (!$revision) {
                return new WP_Error('not_found', 'No revision with that id.', ['status' => 404]);
            }
            $post = Posts::find((int) $revision->post_parent, 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $writable = Guard::check_write($post);
            if (is_wp_error($writable)) {
                return $writable;
            }
            $before = Snapshot::post($post->ID);
            if (!wp_restore_post_revision($revision->ID)) {
                return new WP_Error('restore_failed', 'WordPress could not restore it.');
            }
            ChangeSet::record('post', $post->ID, $before, Snapshot::post($post->ID), 'Restored revision ' . $revision->ID . ' of "' . $post->post_title . '"');
            return Posts::summary(get_post($post->ID));
        },
    ],

    'content-bulk' => [
        'label' => 'Bulk edit content',
        'description' => 'Applies one change to several items at once: set status, author, terms (add or replace), or move to/out of the trash. The site limits how many items one call may touch.',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => current_user_can('edit_posts'),
        'input' => [
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1],
            'action' => ['type' => 'string', 'enum' => ['status', 'author', 'terms', 'trash', 'restore']],
            'status' => ['type' => 'string', 'enum' => ['draft', 'pending', 'publish', 'private']],
            'author' => ['type' => 'integer', 'minimum' => 1],
            'terms' => ['type' => 'object', 'description' => 'For action terms: {"taxonomy": ["name or id", …]}.'],
            'append' => ['type' => 'boolean', 'default' => true, 'description' => 'For action terms: add to the existing terms (true) or replace them (false).'],
        ],
        'required' => ['ids', 'action'],
        'execute' => static function (array $in): array|WP_Error {
            $ids = array_values(array_unique(array_map('intval', $in['ids'])));
            if (count($ids) > Guard::bulk_limit()) {
                return new WP_Error('too_many', sprintf('This site allows %d items per bulk call; you sent %d. Split them.', Guard::bulk_limit(), count($ids)), ['status' => 400]);
            }
            $done = [];
            $failed = [];
            foreach ($ids as $id) {
                $cap = in_array($in['action'], ['trash', 'restore'], true) ? 'delete_post' : 'edit_post';
                $post = Posts::find($id, $cap);
                $writable = is_wp_error($post) ? $post : Guard::check_write($post);
                if (!is_wp_error($writable) && $in['action'] === 'trash' && Guard::draft_only()) {
                    $writable = new WP_Error('concierge_draft_only', 'This site does not let AI delete.');
                }
                if (is_wp_error($writable)) {
                    $failed[] = ['id' => $id, 'error' => $writable->get_error_message()];
                    continue;
                }
                $result = match ($in['action']) {
                    'status' => isset($in['status']) ? Posts::save(['status' => $in['status']], $post) : new WP_Error('missing', 'status is required.'),
                    'author' => isset($in['author']) ? Posts::save(['author' => $in['author']], $post) : new WP_Error('missing', 'author is required.'),
                    'terms' => (static function () use ($post, $in) {
                        if (empty($in['terms']) || !is_array($in['terms'])) {
                            return new WP_Error('missing', 'terms is required.');
                        }
                        $terms = $in['terms'];
                        if ($in['append']) {
                            foreach ($terms as $taxonomy => $values) {
                                $current = wp_get_object_terms($post->ID, (string) $taxonomy, ['fields' => 'ids']);
                                $terms[$taxonomy] = array_merge(is_wp_error($current) ? [] : $current, (array) $values);
                            }
                        }
                        return Posts::save(['terms' => $terms], $post);
                    })(),
                    'trash' => (static function () use ($post) {
                        $before = Snapshot::post($post->ID);
                        if (!wp_trash_post($post->ID)) {
                            return new WP_Error('failed', 'Could not trash it.');
                        }
                        ChangeSet::record('post', $post->ID, $before, Snapshot::post($post->ID), 'Trashed "' . $post->post_title . '"');
                        return true;
                    })(),
                    'restore' => (static function () use ($post) {
                        $before = Snapshot::post($post->ID);
                        wp_untrash_post($post->ID);
                        ChangeSet::record('post', $post->ID, $before, Snapshot::post($post->ID), 'Restored "' . $post->post_title . '"');
                        return true;
                    })(),
                    default => new WP_Error('invalid_action', 'Unknown action.'),
                };
                if (is_wp_error($result)) {
                    $failed[] = ['id' => $id, 'error' => $result->get_error_message()];
                } else {
                    $done[] = $id;
                }
            }
            return ['done' => $done, 'failed' => $failed];
        },
    ],

    'content-meta-get' => [
        'label' => 'Read custom fields',
        'description' => 'The custom fields of an item that are not private to a plugin.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => static fn (array $in): bool => $can_post('edit_post', $in['id'] ?? null, 'edit_posts'),
        'input' => ['id' => Schema::id()],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'edit_post');
            return is_wp_error($post) ? $post : ['id' => $post->ID, 'meta' => Meta::readable($post)];
        },
    ],

    'content-meta-update' => [
        'label' => 'Update custom fields',
        'description' => 'Sets custom fields of an item ({"key": value}); null deletes one. Fields private to a plugin are refused.',
        'scope' => 'content:write',
        'idempotent' => true,
        'capability' => $can_edit,
        'input' => ['id' => Schema::id(), 'meta' => ['type' => 'object']],
        'required' => ['id', 'meta'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $writable = Guard::check_write($post);
            if (is_wp_error($writable)) {
                return $writable;
            }
            $before = Snapshot::post($post->ID);
            $result = Meta::update($post, (array) $in['meta']);
            if (is_wp_error($result)) {
                return $result;
            }
            ChangeSet::record('post', $post->ID, $before, Snapshot::post($post->ID), 'Changed custom fields of "' . $post->post_title . '"');
            return ['id' => $post->ID, 'meta' => Meta::readable(get_post($post->ID))];
        },
    ],
];

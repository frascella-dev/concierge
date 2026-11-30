<?php

/**
 * The media library: find files, add them (from a URL or base64), describe them (alt text,
 * captions), edit images.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Audit\ChangeSet;
use Concierge\Audit\Handlers;
use Concierge\Content\Media;
use Concierge\Policy\Guard;

$find = static function (int $id, string $cap = 'edit_post'): WP_Post|WP_Error {
    $post = get_post($id);
    if (!$post || $post->post_type !== 'attachment') {
        return new WP_Error('not_found', sprintf('No media with id %d.', $id), ['status' => 404]);
    }
    if (!current_user_can($cap, $id)) {
        return new WP_Error('forbidden', 'Your account cannot change this file.', ['status' => 403]);
    }
    if (Guard::is_protected($id)) {
        return new WP_Error('concierge_protected', 'This file is protected: the site owner does not allow AI to change it.', ['status' => 403]);
    }
    return $post;
};

return [
    'media-list' => [
        'label' => 'List media',
        'description' => 'Files in the media library, newest first: id, title, URL, type, alt text, size. Filter by type, search, or images missing alt text.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'upload_files',
        'input' => [
            'search' => ['type' => 'string'],
            'type' => ['type' => 'string', 'enum' => ['image', 'video', 'audio', 'application', 'text', 'any'], 'default' => 'any'],
            'missing_alt' => ['type' => 'boolean', 'default' => false, 'description' => 'Only images without alt text.'],
            'unattached' => ['type' => 'boolean', 'default' => false],
        ] + Schema::paging(20, 100),
        'execute' => static function (array $in): array {
            $args = [
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'posts_per_page' => $in['per_page'],
                'paged' => $in['page'],
                'orderby' => 'date',
                'order' => 'DESC',
            ];
            if ($in['type'] !== 'any') {
                $args['post_mime_type'] = $in['type'];
            }
            if (!empty($in['search'])) {
                $args['s'] = $in['search'];
            }
            if ($in['unattached']) {
                $args['post_parent'] = 0;
            }
            if ($in['missing_alt']) {
                $args['post_mime_type'] = 'image';
                $args['meta_query'] = [['relation' => 'OR', ['key' => '_wp_attachment_image_alt', 'compare' => 'NOT EXISTS'], ['key' => '_wp_attachment_image_alt', 'value' => '']]]; // phpcs:ignore WordPress.DB.SlowDBQuery
            }
            $query = new WP_Query($args);
            return [
                'items' => array_map(static fn (WP_Post $p) => Media::describe($p->ID), $query->posts),
                'total' => (int) $query->found_posts,
                'page' => (int) $in['page'],
                'pages' => (int) $query->max_num_pages,
            ];
        },
    ],

    'media-get' => [
        'label' => 'Media details',
        'description' => 'One file: URL, sizes, alt text, caption, description, dimensions, and the content that uses it.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'upload_files',
        'input' => ['id' => Schema::id('media')],
        'required' => ['id'],
        'execute' => static function (array $in) use ($find): array|WP_Error {
            $post = $find((int) $in['id'], 'read_post');
            return is_wp_error($post) ? $post : Media::describe($post->ID, true);
        },
    ],

    'media-upload' => [
        'label' => 'Add media',
        'description' => 'Adds a file to the media library from a public URL (downloaded by the site) or from base64 data with a filename. Set alt text for images. Optionally attach it to an item or make it the item\'s featured image.',
        'scope' => 'media:write',
        'capability' => 'upload_files',
        'open_world' => true,
        'input' => [
            'url' => ['type' => 'string', 'description' => 'A public http(s) URL.'],
            'data' => ['type' => 'string', 'description' => 'Base64 file content (or a data: URL), with filename.'],
            'filename' => ['type' => 'string'],
            'title' => ['type' => 'string'],
            'alt' => ['type' => 'string', 'description' => 'Alt text: what the image shows, for people who cannot see it.'],
            'caption' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'attach_to' => ['type' => 'integer', 'minimum' => 1],
            'set_featured' => ['type' => 'boolean', 'default' => false, 'description' => 'Make it the featured image of attach_to.'],
        ],
        'execute' => static function (array $in): array|WP_Error {
            $parent = (int) ($in['attach_to'] ?? 0);
            if ($parent > 0 && !current_user_can('edit_post', $parent)) {
                return new WP_Error('forbidden', 'Your account cannot edit the item to attach it to.', ['status' => 403]);
            }
            if ($parent > 0 && $in['set_featured']) {
                $writable = Guard::check_write(get_post($parent));
                if (is_wp_error($writable)) {
                    return $writable;
                }
            }
            $fields = array_intersect_key($in, array_flip(['title', 'alt', 'caption', 'description', 'filename']));
            if (!empty($in['url'])) {
                $id = Media::sideload((string) $in['url'], $parent, $fields);
            } elseif (!empty($in['data']) && !empty($in['filename'])) {
                $id = Media::from_base64((string) $in['data'], (string) $in['filename'], $parent, $fields);
            } else {
                return new WP_Error('missing', 'Pass url, or data with filename.', ['status' => 400]);
            }
            if (is_wp_error($id)) {
                return $id;
            }
            if ($in['set_featured'] && $parent > 0 && wp_attachment_is_image($id)) {
                set_post_thumbnail($parent, $id);
            }
            return Media::describe($id, true);
        },
    ],

    'media-update' => [
        'label' => 'Describe media',
        'description' => 'Changes a file\'s title, alt text, caption or description.',
        'scope' => 'media:write',
        'idempotent' => true,
        'capability' => 'upload_files',
        'input' => [
            'id' => Schema::id('media'),
            'title' => ['type' => 'string'],
            'alt' => ['type' => 'string'],
            'caption' => ['type' => 'string'],
            'description' => ['type' => 'string'],
        ],
        'required' => ['id'],
        'execute' => static function (array $in) use ($find): array|WP_Error {
            $post = $find((int) $in['id']);
            if (is_wp_error($post)) {
                return $post;
            }
            $before = Handlers::media($post->ID);
            $data = ['ID' => $post->ID];
            if (isset($in['title'])) {
                $data['post_title'] = sanitize_text_field($in['title']);
            }
            if (isset($in['caption'])) {
                $data['post_excerpt'] = wp_kses_post($in['caption']);
            }
            if (isset($in['description'])) {
                $data['post_content'] = wp_kses_post($in['description']);
            }
            if (count($data) > 1) {
                wp_update_post(wp_slash($data));
            }
            if (isset($in['alt'])) {
                update_post_meta($post->ID, '_wp_attachment_image_alt', sanitize_text_field($in['alt']));
            }
            ChangeSet::record('media', $post->ID, $before, Handlers::media($post->ID), 'Described "' . $post->post_title . '"');
            return Media::describe($post->ID);
        },
    ],

    'media-delete' => [
        'label' => 'Delete media',
        'description' => 'Deletes a file and its resized copies from the media library, permanently. Content that shows it will show a broken image: check used_in with media_get first.',
        'scope' => 'media:write',
        'destructive' => true,
        'capability' => static fn (array $in): bool => empty($in['id']) ? current_user_can('delete_posts') : current_user_can('delete_post', (int) $in['id']),
        'input' => ['id' => Schema::id('media')],
        'required' => ['id'],
        'execute' => static function (array $in) use ($find): array|WP_Error {
            $post = $find((int) $in['id'], 'delete_post');
            if (is_wp_error($post)) {
                return $post;
            }
            if (Guard::draft_only()) {
                return new WP_Error('concierge_draft_only', 'This site does not let AI delete.', ['status' => 403]);
            }
            $title = $post->post_title;
            if (!wp_delete_attachment($post->ID, true)) {
                return new WP_Error('delete_failed', 'WordPress could not delete it.');
            }
            ChangeSet::touch('attachment', $post->ID);
            return ['deleted' => true, 'id' => $post->ID, 'title' => $title];
        },
    ],

    'media-edit-image' => [
        'label' => 'Edit an image',
        'description' => 'Crops, resizes, rotates or flips an image. Saves a new copy in the media library by default (save_as "new"), or replaces the file (save_as "replace").',
        'scope' => 'media:write',
        'capability' => 'upload_files',
        'input' => [
            'id' => Schema::id('media'),
            'operations' => [
                'type' => 'array',
                'minItems' => 1,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'op' => ['type' => 'string', 'enum' => ['crop', 'resize', 'rotate', 'flip']],
                        'x' => ['type' => 'integer', 'minimum' => 0], 'y' => ['type' => 'integer', 'minimum' => 0],
                        'width' => ['type' => 'integer', 'minimum' => 1], 'height' => ['type' => 'integer', 'minimum' => 1],
                        'degrees' => ['type' => 'integer', 'enum' => [90, 180, 270]],
                        'horizontal' => ['type' => 'boolean'], 'vertical' => ['type' => 'boolean'],
                    ],
                    'required' => ['op'],
                ],
            ],
            'save_as' => ['type' => 'string', 'enum' => ['new', 'replace'], 'default' => 'new'],
        ],
        'required' => ['id', 'operations'],
        'execute' => static function (array $in) use ($find): array|WP_Error {
            $post = $find((int) $in['id']);
            if (is_wp_error($post)) {
                return $post;
            }
            if (!wp_attachment_is_image($post->ID)) {
                return new WP_Error('invalid_image', 'That file is not an image.', ['status' => 400]);
            }
            if ($in['save_as'] === 'replace' && Guard::draft_only()) {
                return new WP_Error('concierge_draft_only', 'This site only lets AI work on drafts: save the edited image as a new file (save_as: new).', ['status' => 403]);
            }
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $file = get_attached_file($post->ID);
            $editor = wp_get_image_editor((string) $file);
            if (is_wp_error($editor)) {
                return $editor;
            }
            foreach ($in['operations'] as $op) {
                $result = match ($op['op']) {
                    'crop' => $editor->crop((int) ($op['x'] ?? 0), (int) ($op['y'] ?? 0), (int) ($op['width'] ?? 0), (int) ($op['height'] ?? 0)),
                    'resize' => $editor->resize((int) ($op['width'] ?? 0), isset($op['height']) ? (int) $op['height'] : null, false),
                    'rotate' => $editor->rotate(-(int) ($op['degrees'] ?? 90)),
                    'flip' => $editor->flip(!empty($op['vertical']), !empty($op['horizontal'])),
                    default => new WP_Error('invalid_operation', 'Unknown image operation.'),
                };
                if (is_wp_error($result)) {
                    return $result;
                }
            }
            if ($in['save_as'] === 'replace') {
                $saved = $editor->save((string) $file);
                if (is_wp_error($saved)) {
                    return $saved;
                }
                wp_update_attachment_metadata($post->ID, wp_generate_attachment_metadata($post->ID, (string) $file));
                ChangeSet::touch('attachment', $post->ID);
                return Media::describe($post->ID, true);
            }
            $info = pathinfo((string) $file);
            $target = wp_unique_filename($info['dirname'], $info['filename'] . '-edited.' . ($info['extension'] ?? 'jpg'));
            $saved = $editor->save($info['dirname'] . '/' . $target);
            if (is_wp_error($saved)) {
                return $saved;
            }
            $id = wp_insert_attachment([
                'post_title' => $post->post_title . ' (edited)',
                'post_mime_type' => $saved['mime-type'],
                'post_parent' => $post->post_parent,
            ], $saved['path'], $post->post_parent, true);
            if (is_wp_error($id)) {
                return $id;
            }
            wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $saved['path']));
            update_post_meta($id, '_wp_attachment_image_alt', get_post_meta($post->ID, '_wp_attachment_image_alt', true));
            ChangeSet::record('attachment', $id, null, ['id' => $id], 'Edited copy of "' . $post->post_title . '"');
            return Media::describe($id, true);
        },
    ],
];

<?php

/**
 * A copy of a post: fields, terms, custom fields (builder data included), featured image.
 */

declare(strict_types=1);

namespace Concierge\Content;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;
use WP_Error;
use WP_Post;

final class Duplicator
{
    private const SKIP_META = ['_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', Proposals::META, '_elementor_css', '_elementor_page_assets'];

    /** @param array{status?:string,title?:string,language?:string} $args */
    public static function duplicate(WP_Post $post, array $args = []): int|WP_Error
    {
        $type = get_post_type_object($post->post_type);
        if (!$type || !current_user_can($type->cap->create_posts)) {
            return new WP_Error('forbidden', 'Your account cannot create this kind of content.', ['status' => 403]);
        }
        $id = wp_insert_post(wp_slash([
            'post_type' => $post->post_type,
            'post_status' => $args['status'] ?? 'draft',
            'post_title' => $args['title'] ?? sprintf('%s (copy)', $post->post_title),
            'post_content' => $post->post_content,
            'post_excerpt' => $post->post_excerpt,
            'post_parent' => $post->post_parent,
            'menu_order' => $post->menu_order,
            'post_author' => get_current_user_id(),
            'comment_status' => $post->comment_status,
            'ping_status' => $post->ping_status,
        ]), true);
        if (is_wp_error($id)) {
            return $id;
        }
        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            if (in_array($taxonomy, ['post_translations'], true)) {
                continue;
            }
            $terms = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'ids']);
            if (!is_wp_error($terms)) {
                wp_set_object_terms($id, $terms, $taxonomy);
            }
        }
        foreach (get_post_meta($post->ID) as $key => $values) {
            if (in_array($key, self::SKIP_META, true)) {
                continue;
            }
            foreach ($values as $value) {
                add_post_meta($id, (string) $key, wp_slash(maybe_unserialize($value)));
            }
        }
        if (!empty($args['language'])) {
            Languages::set_post_language($id, $args['language']);
        }
        ChangeSet::record('post', $id, null, Snapshot::post($id), 'Duplicated "' . $post->post_title . '"');
        return (int) $id;
    }
}

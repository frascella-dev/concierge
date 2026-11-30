<?php

/**
 * The state of an object, as much of it as an AI tool can change, so it can be restored.
 */

declare(strict_types=1);

namespace Concierge\Audit;

use Concierge\Content\Meta;

final class Snapshot
{
    /** @return array<string,mixed>|null */
    public static function post(int $id): ?array
    {
        $post = get_post($id);
        if (!$post) {
            return null;
        }
        $terms = [];
        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            $ids = wp_get_object_terms($id, $taxonomy, ['fields' => 'ids']);
            if (!is_wp_error($ids)) {
                $terms[$taxonomy] = array_map('intval', $ids);
            }
        }
        return [
            'fields' => [
                'post_title' => $post->post_title,
                'post_content' => $post->post_content,
                'post_excerpt' => $post->post_excerpt,
                'post_status' => $post->post_status,
                'post_name' => $post->post_name,
                'post_parent' => (int) $post->post_parent,
                'menu_order' => (int) $post->menu_order,
                'post_author' => (int) $post->post_author,
                'post_date' => $post->post_date,
                'post_date_gmt' => $post->post_date_gmt,
                'comment_status' => $post->comment_status,
                'post_password' => $post->post_password,
            ],
            'type' => $post->post_type,
            'terms' => $terms,
            'thumbnail' => (int) get_post_thumbnail_id($id),
            'template' => (string) get_post_meta($id, '_wp_page_template', true),
            'meta' => Meta::readable($post),
            'sticky' => $post->post_type === 'post' && is_sticky($id),
        ];
    }

    /** @return array<string,mixed>|null */
    public static function term(int $id): ?array
    {
        $term = get_term($id);
        if (!$term || is_wp_error($term)) {
            return null;
        }
        return [
            'taxonomy' => $term->taxonomy,
            'name' => $term->name,
            'slug' => $term->slug,
            'description' => $term->description,
            'parent' => (int) $term->parent,
        ];
    }

    /** @return array{exists:bool,value:mixed} */
    public static function option(string $name): array
    {
        $missing = new \stdClass();
        $value = get_option($name, $missing);
        return $value === $missing ? ['exists' => false, 'value' => null] : ['exists' => true, 'value' => $value];
    }

    /** @return array<string,mixed>|null */
    public static function comment(int $id): ?array
    {
        $comment = get_comment($id);
        if (!$comment) {
            return null;
        }
        return [
            'comment_content' => $comment->comment_content,
            'comment_approved' => (string) $comment->comment_approved,
            'comment_post_ID' => (int) $comment->comment_post_ID,
        ];
    }

    /** @return array<string,mixed>|null */
    public static function user(int $id): ?array
    {
        $user = get_userdata($id);
        if (!$user) {
            return null;
        }
        return [
            'display_name' => $user->display_name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'nickname' => $user->nickname,
            'description' => $user->description,
            'user_url' => $user->user_url,
            'user_email' => $user->user_email,
            'roles' => array_values($user->roles),
        ];
    }
}

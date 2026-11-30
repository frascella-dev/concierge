<?php

/**
 * Custom fields of a post: which ones an AI may read and write.
 *
 * Readable: fields registered for REST, and public fields (no leading underscore), minus
 * anything that looks like a secret. Writable: the same, when WordPress's own meta
 * capability check (edit_post_meta, with the field's auth_callback) agrees.
 */

declare(strict_types=1);

namespace Concierge\Content;

use Concierge\Audit\Redactor;
use WP_Error;
use WP_Post;

final class Meta
{
    /** @return array<string,mixed> */
    public static function readable(WP_Post $post): array
    {
        $registered = get_registered_meta_keys('post', $post->post_type);
        $out = [];
        foreach (get_post_meta($post->ID) as $key => $values) {
            $key = (string) $key;
            if (!self::visible($key, $registered)) {
                continue;
            }
            $values = array_map('maybe_unserialize', $values);
            $single = $registered[$key]['single'] ?? (count($values) === 1);
            $out[$key] = $single ? $values[0] : $values;
        }
        ksort($out);
        return $out;
    }

    /**
     * @param array<string,mixed> $registered
     */
    private static function visible(string $key, array $registered): bool
    {
        if (Redactor::is_secret_key($key)) {
            return false;
        }
        if (isset($registered[$key]) && !empty($registered[$key]['show_in_rest'])) {
            return true;
        }
        return !is_protected_meta($key, 'post');
    }

    /**
     * Sets fields; null deletes one.
     *
     * @param array<string,mixed> $meta
     */
    public static function update(WP_Post $post, array $meta): bool|WP_Error
    {
        $registered = get_registered_meta_keys('post', $post->post_type);
        foreach ($meta as $key => $value) {
            $key = (string) $key;
            if (!self::visible($key, $registered)) {
                return new WP_Error('meta_protected', sprintf('The field "%s" is private to its plugin and cannot be changed here.', $key), ['status' => 403]);
            }
            $cap = $value === null ? 'delete_post_meta' : (metadata_exists('post', $post->ID, $key) ? 'edit_post_meta' : 'add_post_meta');
            if (!current_user_can($cap, $post->ID, $key)) {
                return new WP_Error('forbidden', sprintf('Your account cannot change the field "%s".', $key), ['status' => 403]);
            }
            if ($value === null) {
                delete_post_meta($post->ID, $key);
                continue;
            }
            if (isset($registered[$key]['sanitize_callback']) || isset($registered[$key]['type'])) {
                $value = sanitize_meta($key, $value, 'post', $post->post_type);
            }
            if (is_array($value) && empty($registered[$key]['single']) && array_is_list($value) && isset($registered[$key]) && empty($registered[$key]['single'])) {
                delete_post_meta($post->ID, $key);
                foreach ($value as $item) {
                    add_post_meta($post->ID, $key, wp_slash($item));
                }
                continue;
            }
            update_post_meta($post->ID, $key, wp_slash($value));
        }
        return true;
    }
}

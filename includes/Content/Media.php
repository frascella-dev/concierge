<?php

/**
 * Files into the media library: from a URL (fetched safely) or from base64.
 *
 * URLs go through wp_safe_remote_get: public hosts only, no redirects to private addresses,
 * a size limit, and WordPress's own type checks on the file before it is kept.
 */

declare(strict_types=1);

namespace Concierge\Content;

use Concierge\Audit\ChangeSet;
use WP_Error;

final class Media
{
    public static function max_bytes(): int
    {
        /** The largest file an AI may add, in bytes. */
        return (int) apply_filters('concierge_max_upload_bytes', min(wp_max_upload_size(), 50 * MB_IN_BYTES));
    }

    /** @param array<string,mixed> $fields title, alt, caption, description */
    public static function sideload(string $url, int $parent = 0, array $fields = []): int|WP_Error
    {
        if (!current_user_can('upload_files')) {
            return new WP_Error('forbidden', 'Your account cannot upload files.', ['status' => 403]);
        }
        $url = esc_url_raw(trim($url));
        if (!wp_http_validate_url($url)) {
            return new WP_Error('invalid_url', 'The URL must be a public http(s) address.', ['status' => 400]);
        }
        self::load_admin_files();

        $tmp = wp_tempnam((string) wp_parse_url($url, PHP_URL_PATH));
        $response = wp_safe_remote_get($url, [
            'timeout' => 30,
            'stream' => true,
            'filename' => $tmp,
            'limit_response_size' => self::max_bytes(),
            'redirection' => 3,
            'user-agent' => 'WordPress/' . get_bloginfo('version') . '; Concierge',
        ]);
        if (is_wp_error($response)) {
            wp_delete_file($tmp);
            return new WP_Error('download_failed', 'Could not download the file: ' . $response->get_error_message(), ['status' => 400]);
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            wp_delete_file($tmp);
            return new WP_Error('download_failed', sprintf('The URL answered HTTP %d.', $code), ['status' => 400]);
        }
        if (filesize($tmp) >= self::max_bytes()) {
            wp_delete_file($tmp);
            return new WP_Error('too_large', sprintf('The file is larger than %s.', size_format(self::max_bytes())), ['status' => 400]);
        }

        $name = self::filename($url, (string) wp_remote_retrieve_header($response, 'content-type'), $fields['filename'] ?? null);
        return self::store($tmp, $name, $parent, $fields);
    }

    /** @param array<string,mixed> $fields */
    public static function from_base64(string $data, string $filename, int $parent = 0, array $fields = []): int|WP_Error
    {
        if (!current_user_can('upload_files')) {
            return new WP_Error('forbidden', 'Your account cannot upload files.', ['status' => 403]);
        }
        if (preg_match('/^data:[^;]+;base64,/', $data)) {
            $data = substr($data, (int) strpos($data, ',') + 1);
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false || $bytes === '') {
            return new WP_Error('invalid_data', 'data must be base64.', ['status' => 400]);
        }
        if (strlen($bytes) > self::max_bytes()) {
            return new WP_Error('too_large', sprintf('The file is larger than %s.', size_format(self::max_bytes())), ['status' => 400]);
        }
        self::load_admin_files();
        $tmp = wp_tempnam($filename);
        file_put_contents($tmp, $bytes); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temp file of our own
        return self::store($tmp, sanitize_file_name($filename), $parent, $fields);
    }

    /** @param array<string,mixed> $fields */
    private static function store(string $tmp, string $name, int $parent, array $fields): int|WP_Error
    {
        $check = wp_check_filetype_and_ext($tmp, $name);
        if (empty($check['type'])) {
            wp_delete_file($tmp);
            return new WP_Error('invalid_type', sprintf('"%s" is not a file type this site accepts.', $name), ['status' => 400]);
        }
        if (!empty($check['proper_filename'])) {
            $name = $check['proper_filename'];
        }
        $file = ['name' => $name, 'tmp_name' => $tmp];
        $post = [];
        if (!empty($fields['title'])) {
            $post['post_title'] = sanitize_text_field((string) $fields['title']);
        }
        if (!empty($fields['caption'])) {
            $post['post_excerpt'] = wp_kses_post((string) $fields['caption']);
        }
        if (!empty($fields['description'])) {
            $post['post_content'] = wp_kses_post((string) $fields['description']);
        }
        $id = media_handle_sideload($file, $parent, null, $post);
        if (is_wp_error($id)) {
            wp_delete_file($tmp);
            return $id;
        }
        if (!empty($fields['alt'])) {
            update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field((string) $fields['alt']));
        }
        ChangeSet::record('attachment', $id, null, ['id' => $id], 'Uploaded "' . $name . '"');
        return (int) $id;
    }

    private static function filename(string $url, string $content_type, mixed $wanted): string
    {
        if (is_string($wanted) && $wanted !== '') {
            return sanitize_file_name($wanted);
        }
        $base = sanitize_file_name(wp_basename((string) wp_parse_url($url, PHP_URL_PATH)));
        if ($base === '' || !str_contains($base, '.')) {
            $ext = array_search(strtok($content_type, ';'), wp_get_mime_types(), true);
            $ext = $ext ? explode('|', (string) $ext)[0] : 'bin';
            $base = ($base !== '' ? $base : 'file') . '.' . $ext;
        }
        return $base;
    }

    private static function load_admin_files(): void
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
    }

    /** @return array<string,mixed> */
    public static function describe(int $id, bool $full = false): array
    {
        $post = get_post($id);
        $meta = wp_get_attachment_metadata($id) ?: [];
        $out = [
            'id' => $id,
            'title' => $post ? $post->post_title : '',
            'url' => wp_get_attachment_url($id) ?: '',
            'mime_type' => (string) get_post_mime_type($id),
            'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
            'caption' => $post ? $post->post_excerpt : '',
            'date' => $post ? Posts::date($post->post_date_gmt, $post->post_date) : '',
        ];
        if (!empty($meta['width'])) {
            $out['width'] = (int) $meta['width'];
            $out['height'] = (int) $meta['height'];
        }
        if ($full) {
            $out['description'] = $post ? $post->post_content : '';
            $out['parent'] = $post ? (int) $post->post_parent : 0;
            $out['filesize'] = (int) ($meta['filesize'] ?? 0);
            $out['sizes'] = [];
            foreach ((array) ($meta['sizes'] ?? []) as $size => $info) {
                $src = wp_get_attachment_image_src($id, $size);
                $out['sizes'][$size] = ['url' => $src ? $src[0] : '', 'width' => (int) $info['width'], 'height' => (int) $info['height']];
            }
            $out['used_in'] = self::used_in($id);
        }
        return $out;
    }

    /** @return list<int> posts that show this file as featured image or in their content */
    public static function used_in(int $id): array
    {
        global $wpdb;
        $featured = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %d LIMIT 50", $id));
        $in_content = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 50",
            '%wp-image-' . $id . '"%',
            '%"id":' . $id . '%'
        ));
        return array_values(array_unique(array_map('intval', array_merge($featured, $in_content))));
    }
}

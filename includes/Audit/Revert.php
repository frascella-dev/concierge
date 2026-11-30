<?php

/**
 * Puts a recorded change back.
 *
 * Each object type restores its "before" state. When the object changed again since the
 * recorded change, reverting would also undo that later change: it is refused unless
 * forced, and the answer says what changed. The revert itself is recorded, so it can be
 * reverted in turn.
 */

declare(strict_types=1);

namespace Concierge\Audit;

use Concierge\Connection;
use Concierge\Policy\Guard;
use WP_Error;

final class Revert
{
    /** The permission an AI connection needs to undo changes to each kind of object. */
    private const SCOPES = [
        'post' => 'content:write', 'term' => 'content:write', 'meta' => 'content:write', 'elementor' => 'content:write',
        'acf' => 'content:write', 'seo_yoast_term' => 'content:write',
        'attachment' => 'media:write', 'media' => 'media:write',
        'comment' => 'comments:moderate',
        'user' => 'users:manage',
        'option' => 'site:manage', 'menu' => 'site:manage', 'template' => 'site:manage', 'global_styles' => 'site:manage',
        'custom_css' => 'site:manage', 'seo_redirect' => 'site:manage',
        'plugin' => 'extensions:manage', 'theme' => 'extensions:manage',
        'wc_post' => 'woocommerce:write', 'wc_order' => 'woocommerce:write',
        'file' => 'developer',
    ];

    /**
     * What an AI connection may undo: changes of kinds its scopes cover, its own person's
     * changes (administrators: anyone's), and never onto protected content or, in
     * drafts-only mode, published content. People (admin screen, WP-CLI) are not limited.
     *
     * @param array<string,mixed> $change
     */
    private static function agent_refusal(array $change, string $type, string $id): ?WP_Error
    {
        $connection = Connection::current();
        if ($connection === null || in_array($connection->channel, ['cli', 'admin'], true)) {
            return null;
        }
        $scope = self::SCOPES[$type] ?? 'site:manage';
        if ($type === 'acf' && !preg_match('/^(\d+|term_\d+|user_\d+)$/', $id)) {
            $scope = 'site:manage';
        }
        if (!$connection->allows($scope)) {
            return new WP_Error('insufficient_scope', sprintf('Undoing changes to %s needs the %s permission, which this connection does not have.', $type, $scope), ['status' => 403]);
        }
        if (!current_user_can('manage_options')) {
            global $wpdb;
            $log = \Concierge\Install\Installer::table('log');
            $owner = (int) $wpdb->get_var($wpdb->prepare("SELECT user_id FROM {$log} WHERE id = %d", (int) $change['log_id'])); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ($owner !== $connection->user_id) {
                return new WP_Error('forbidden', 'You can only undo your own changes; an administrator can undo anyone\'s.', ['status' => 403]);
            }
        }
        $post_id = match ($type) {
            'post', 'elementor', 'wc_post' => (int) $id,
            'acf' => ctype_digit($id) ? (int) $id : 0,
            'meta' => Handlers::parse_meta_ref($id)[0] === 'post' ? Handlers::parse_meta_ref($id)[1] : 0,
            default => 0,
        };
        $post = $post_id > 0 ? get_post($post_id) : null;
        if ($post) {
            $writable = Guard::writable($post);
            if (is_wp_error($writable)) {
                return $writable;
            }
            if (Guard::draft_only() && $post->post_status === 'publish') {
                return new WP_Error('concierge_draft_only', 'This site only lets AI change drafts: undoing this would change published content. Ask a person to undo it from Concierge → Activity.', ['status' => 403]);
            }
        }
        return null;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function change(int $change_id, bool $force = false): array|WP_Error
    {
        $change = ChangeSet::get($change_id);
        if ($change === null) {
            return new WP_Error('not_found', sprintf('No change #%d.', $change_id), ['status' => 404]);
        }
        if ($change['reverted_at'] !== null) {
            return new WP_Error('already_reverted', sprintf('Change #%d was already reverted.', $change_id), ['status' => 409]);
        }
        $type = (string) $change['object_type'];
        $id = (string) $change['object_ref'];
        $refused = self::agent_refusal($change, $type, $id);
        if ($refused !== null) {
            return $refused;
        }

        $current = self::current($type, $id);
        if (!$force && $current !== null && $change['after'] !== null && !self::same($current, $change['after'])) {
            return new WP_Error('changed_since', sprintf(
                'The %s %s changed again after change #%d. Reverting would undo the later edits too; call again with force: true to do it anyway.',
                $type,
                $id,
                $change_id
            ), ['status' => 409]);
        }

        $result = match ($type) {
            'post' => self::post((int) $id, $change['before'], $current),
            'term' => self::term((int) $id, $change['before']),
            'option' => self::option($id, $change['before']),
            'comment' => self::comment((int) $id, $change['before']),
            'user' => self::user((int) $id, $change['before']),
            'attachment' => self::attachment((int) $id, $change['before']),
            default => Handlers::handles($type) ? Handlers::revert($type, $id, $change['before']) : apply_filters('concierge_revert_' . $type, new WP_Error('not_revertable', sprintf('Changes to %s cannot be reverted automatically.', $type)), $id, $change['before'], $change),
        };
        if (is_wp_error($result)) {
            return $result;
        }
        ChangeSet::mark_reverted($change_id);
        ChangeSet::record($type, $id, $current, self::current($type, $id), 'Reverted change #' . $change_id);
        return ['reverted' => $change_id, 'object' => $type . ':' . $id, 'summary' => $change['summary']];
    }

    /** Reverts every change one tool call made, newest first. */
    public static function log(int $log_id, bool $force = false): array|WP_Error
    {
        global $wpdb;
        $table = \Concierge\Install\Installer::table('changes');
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE log_id = %d AND reverted_at IS NULL ORDER BY id DESC", $log_id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$ids) {
            return new WP_Error('not_found', sprintf('Call #%d changed nothing that can be reverted.', $log_id), ['status' => 404]);
        }
        $done = [];
        foreach ($ids as $id) {
            $result = self::change((int) $id, $force);
            if (is_wp_error($result)) {
                return $result;
            }
            $done[] = $result;
        }
        return ['reverted' => $done];
    }

    private static function current(string $type, string $id): mixed
    {
        return match ($type) {
            'post' => Snapshot::post((int) $id),
            'term' => Snapshot::term((int) $id),
            'option' => Snapshot::option($id),
            'comment' => Snapshot::comment((int) $id),
            'user' => Snapshot::user((int) $id),
            'attachment' => get_post((int) $id) ? ['id' => (int) $id] : null,
            default => Handlers::handles($type) ? Handlers::snapshot($type, $id) : apply_filters('concierge_snapshot_' . $type, null, $id),
        };
    }

    private static function same(mixed $a, mixed $b): bool
    {
        // Only what an edit would visibly change: posts are compared on their fields.
        if (is_array($a) && is_array($b) && isset($a['fields'], $b['fields'])) {
            $keys = ['post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name'];
            return array_intersect_key($a['fields'], array_flip($keys)) == array_intersect_key($b['fields'], array_flip($keys));
        }
        return wp_json_encode($a) === wp_json_encode($b);
    }

    private static function post(int $id, mixed $before, mixed $current): bool|WP_Error
    {
        if ($before === null) {
            // The change created it: reverting moves it to the trash.
            if (!$current) {
                return true;
            }
            if (!current_user_can('delete_post', $id)) {
                return new WP_Error('forbidden', 'Your account cannot delete this content.', ['status' => 403]);
            }
            return wp_trash_post($id) ? true : new WP_Error('revert_failed', 'Could not move it to the trash.');
        }
        if (!$current) {
            return new WP_Error('gone', sprintf('Content %d was deleted permanently and cannot be restored.', $id), ['status' => 410]);
        }
        if (!current_user_can('edit_post', $id)) {
            return new WP_Error('forbidden', 'Your account cannot edit this content.', ['status' => 403]);
        }
        if (($current['fields']['post_status'] ?? '') === 'trash' && $before['fields']['post_status'] !== 'trash') {
            wp_untrash_post($id);
        }
        $fields = $before['fields'];
        $fields['ID'] = $id;
        $updated = wp_update_post(wp_slash($fields), true);
        if (is_wp_error($updated)) {
            return $updated;
        }
        foreach ((array) $before['terms'] as $taxonomy => $ids) {
            wp_set_object_terms($id, array_map('intval', (array) $ids), (string) $taxonomy);
        }
        $before['thumbnail'] ? set_post_thumbnail($id, (int) $before['thumbnail']) : delete_post_thumbnail($id);
        update_post_meta($id, '_wp_page_template', $before['template'] ?: 'default');
        $now = (array) ($current['meta'] ?? []);
        foreach ((array) $before['meta'] as $key => $value) {
            update_post_meta($id, (string) $key, wp_slash($value));
        }
        foreach (array_diff(array_keys($now), array_keys((array) $before['meta'])) as $added) {
            delete_post_meta($id, (string) $added);
        }
        if (get_post_type($id) === 'post') {
            !empty($before['sticky']) ? stick_post($id) : unstick_post($id);
        }
        return true;
    }

    private static function term(int $id, mixed $before): bool|WP_Error
    {
        if ($before === null) {
            $term = get_term($id);
            if (!$term || is_wp_error($term)) {
                return true;
            }
            if (!current_user_can('delete_term', $id)) {
                return new WP_Error('forbidden', 'Your account cannot delete this term.', ['status' => 403]);
            }
            $deleted = wp_delete_term($id, $term->taxonomy);
            return is_wp_error($deleted) ? $deleted : true;
        }
        if (!current_user_can('edit_term', $id)) {
            return new WP_Error('forbidden', 'Your account cannot edit this term.', ['status' => 403]);
        }
        if (!get_term($id)) {
            $created = wp_insert_term($before['name'], $before['taxonomy'], ['slug' => $before['slug'], 'description' => $before['description'], 'parent' => $before['parent']]);
            return is_wp_error($created) ? $created : true;
        }
        $updated = wp_update_term($id, $before['taxonomy'], [
            'name' => $before['name'],
            'slug' => $before['slug'],
            'description' => $before['description'],
            'parent' => $before['parent'],
        ]);
        return is_wp_error($updated) ? $updated : true;
    }

    private static function option(string $name, mixed $before): bool|WP_Error
    {
        if (!current_user_can('manage_options')) {
            return new WP_Error('forbidden', 'Your account cannot change settings.', ['status' => 403]);
        }
        if (!is_array($before) || empty($before['exists'])) {
            delete_option($name);
            return true;
        }
        update_option($name, $before['value']);
        if (in_array($name, ['permalink_structure', 'category_base', 'tag_base'], true)) {
            flush_rewrite_rules(false);
        }
        return true;
    }

    private static function comment(int $id, mixed $before): bool|WP_Error
    {
        if (!current_user_can('edit_comment', $id)) {
            return new WP_Error('forbidden', 'Your account cannot edit this comment.', ['status' => 403]);
        }
        if ($before === null) {
            return wp_delete_comment($id, true) ? true : new WP_Error('revert_failed', 'Could not delete the comment.');
        }
        $updated = wp_update_comment(['comment_ID' => $id, 'comment_content' => $before['comment_content'], 'comment_approved' => $before['comment_approved']], true);
        return is_wp_error($updated) ? $updated : true;
    }

    private static function user(int $id, mixed $before): bool|WP_Error
    {
        if ($before === null) {
            return new WP_Error('not_revertable', 'Created users are not deleted automatically: delete the user from the Users screen if needed.');
        }
        if (!current_user_can('edit_user', $id)) {
            return new WP_Error('forbidden', 'Your account cannot edit this user.', ['status' => 403]);
        }
        $user = get_userdata($id);
        if (!$user) {
            return new WP_Error('gone', 'The user no longer exists.', ['status' => 410]);
        }
        $fields = array_intersect_key($before, array_flip(['display_name', 'first_name', 'last_name', 'nickname', 'description', 'user_url', 'user_email']));
        $fields['ID'] = $id;
        $updated = wp_update_user($fields);
        if (is_wp_error($updated)) {
            return $updated;
        }
        if (current_user_can('promote_user', $id)) {
            $user->set_role('');
            foreach ((array) $before['roles'] as $role) {
                $user->add_role((string) $role);
            }
        }
        return true;
    }

    private static function attachment(int $id, mixed $before): bool|WP_Error
    {
        if ($before === null && get_post($id)) {
            if (!current_user_can('delete_post', $id)) {
                return new WP_Error('forbidden', 'Your account cannot delete this file.', ['status' => 403]);
            }
            return wp_delete_attachment($id, true) ? true : new WP_Error('revert_failed', 'Could not delete the file.');
        }
        return new WP_Error('not_revertable', 'Deleted files cannot be restored.');
    }
}

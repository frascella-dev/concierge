<?php

/**
 * Proposed changes: in draft-only mode an AI never edits published content directly. Its
 * edit lands on a draft copy linked to the original; a person reviews the copy and applies
 * it (Concierge → Activity, or the "Apply" link on the draft), which moves the changes onto
 * the original and deletes the copy.
 */

declare(strict_types=1);

namespace Concierge\Content;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;
use WP_Error;
use WP_Post;

final class Proposals
{
    public const META = '_concierge_proposal_of';

    public static function pending_for(int $post_id): int
    {
        $found = get_posts([
            'post_type' => 'any',
            'post_status' => ['draft', 'pending'],
            'meta_key' => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery
            'meta_value' => (string) $post_id, // phpcs:ignore WordPress.DB.SlowDBQuery
            'fields' => 'ids',
            'posts_per_page' => 1,
            'suppress_filters' => true,
        ]);
        return $found ? (int) $found[0] : 0;
    }

    /** How many proposals wait for review, for the menu badge and the overview. */
    public static function pending_count(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = %s AND p.post_status IN ('draft', 'pending')",
            self::META
        ));
    }

    /**
     * @param array<string,mixed> $input the edit the AI asked for
     * @return array<string,mixed>|WP_Error
     */
    public static function propose(WP_Post $original, array $input): array|WP_Error
    {
        $proposal_id = self::pending_for($original->ID);
        if ($proposal_id === 0) {
            $proposal_id = Duplicator::duplicate($original, ['status' => 'draft', 'title' => $original->post_title]);
            if (is_wp_error($proposal_id)) {
                return $proposal_id;
            }
            update_post_meta($proposal_id, self::META, $original->ID);
        }
        unset($input['id'], $input['status'], $input['slug'], $input['date']);
        $saved = Posts::save($input, get_post($proposal_id));
        if (is_wp_error($saved)) {
            return $saved;
        }
        $saved['proposal_of'] = $original->ID;
        $saved['notices'] = array_merge((array) ($saved['notices'] ?? []), [sprintf(
            'This site only lets AI propose changes to published content. Your edit is saved in draft %d, linked to "%s" (%d); a person reviews and applies it.',
            $proposal_id,
            $original->post_title,
            $original->ID
        )]);
        return $saved;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function apply(int $proposal_id): array|WP_Error
    {
        $proposal = get_post($proposal_id);
        $original_id = (int) get_post_meta($proposal_id, self::META, true);
        $original = $original_id ? get_post($original_id) : null;
        if (!$proposal || !$original) {
            return new WP_Error('not_found', 'No proposal with that id.', ['status' => 404]);
        }
        if (!current_user_can('edit_post', $original_id) || !current_user_can('publish_post', $original_id)) {
            return new WP_Error('forbidden', 'Your account cannot apply changes to this content.', ['status' => 403]);
        }
        $before = Snapshot::post($original_id);
        wp_update_post(wp_slash([
            'ID' => $original_id,
            'post_title' => $proposal->post_title,
            'post_content' => $proposal->post_content,
            'post_excerpt' => $proposal->post_excerpt,
        ]));
        foreach (get_object_taxonomies($original->post_type) as $taxonomy) {
            $ids = wp_get_object_terms($proposal_id, $taxonomy, ['fields' => 'ids']);
            if (!is_wp_error($ids) && !in_array($taxonomy, ['language', 'post_translations'], true)) {
                wp_set_object_terms($original_id, $ids, $taxonomy);
            }
        }
        $thumb = (int) get_post_thumbnail_id($proposal_id);
        $thumb ? set_post_thumbnail($original_id, $thumb) : delete_post_thumbnail($original_id);
        foreach (Meta::readable($proposal) as $key => $value) {
            update_post_meta($original_id, (string) $key, wp_slash($value));
        }
        ChangeSet::record('post', $original_id, $before, Snapshot::post($original_id), 'Applied proposal ' . $proposal_id . ' to "' . $original->post_title . '"');
        /** A proposal was applied: integrations copy what the generic apply does not (page-builder data). */
        do_action('concierge_proposal_applied', $proposal_id, $original_id);
        wp_delete_post($proposal_id, true);
        return ['applied' => $proposal_id, 'post' => $original_id];
    }
}

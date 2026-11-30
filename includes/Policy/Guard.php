<?php

/**
 * The site's rules for what an AI may write: protected content, post types, draft-only.
 *
 * Applied inside the tools, so they hold whatever channel the call came through.
 */

declare(strict_types=1);

namespace Concierge\Policy;

use Concierge\Settings;
use WP_Error;
use WP_Post;

final class Guard
{
    public static function post_type_allowed(string $type): bool
    {
        $allowed = (array) Settings::get('post_types');
        return $allowed === [] || in_array($type, $allowed, true);
    }

    public static function is_protected(int $post_id): bool
    {
        $protected = array_map('intval', (array) Settings::get('protected_posts'));
        if (in_array($post_id, $protected, true)) {
            return true;
        }
        // Translations of a protected page are protected too.
        if (function_exists('pll_get_post_translations')) {
            foreach (pll_get_post_translations($post_id) as $translation) {
                if (in_array((int) $translation, $protected, true)) {
                    return true;
                }
            }
        }
        /** Whether a post is off-limits to AI edits. */
        return (bool) apply_filters('concierge_is_protected', false, $post_id);
    }

    public static function writable(WP_Post $post): bool|WP_Error
    {
        if (self::is_protected($post->ID)) {
            return new WP_Error('concierge_protected', sprintf(
                /* translators: %s: post title */
                __('"%s" is protected: the site owner does not allow AI to change it.', 'concierge'),
                $post->post_title
            ), ['status' => 403]);
        }
        if (!self::post_type_allowed($post->post_type)) {
            return new WP_Error('concierge_post_type', sprintf(
                /* translators: %s: post type */
                __('AI may not edit content of type "%s" on this site.', 'concierge'),
                $post->post_type
            ), ['status' => 403]);
        }
        return true;
    }

    /**
     * Whether an AI may change this item directly: not protected, an allowed type, and, in
     * drafts-only mode, not published (published content changes only through proposals).
     */
    public static function check_write(WP_Post $post): bool|WP_Error
    {
        $writable = self::writable($post);
        if (is_wp_error($writable)) {
            return $writable;
        }
        if (self::draft_only() && in_array($post->post_status, ['publish', 'future', 'private'], true)) {
            return new WP_Error('concierge_draft_only', sprintf(
                /* translators: %s: post title */
                __('This site only lets AI work on drafts: "%s" is published, so it cannot be changed this way.', 'concierge'),
                $post->post_title
            ), ['status' => 403]);
        }
        return true;
    }

    public static function draft_only(): bool
    {
        return (bool) Settings::get('draft_only') && !self::exempt();
    }

    /** Statuses an AI may set in draft-only mode. */
    public static function status_allowed(string $status): bool
    {
        return !self::draft_only() || in_array($status, ['draft', 'pending', 'auto-draft', 'trash'], true);
    }

    /** WP-CLI and the admin's own tool runner are people, not agents. */
    private static function exempt(): bool
    {
        $connection = \Concierge\Connection::current();
        return $connection !== null && in_array($connection->channel, ['cli', 'admin'], true);
    }

    public static function bulk_limit(): int
    {
        return max(1, (int) Settings::get('bulk_limit'));
    }
}

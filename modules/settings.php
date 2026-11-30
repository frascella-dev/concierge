<?php

/**
 * Site settings: the ones WordPress exposes to its own REST API and editor, plus the
 * everyday ones from Settings → General, Reading, Discussion and Media.
 *
 * Settings that could lock people out or open the site (address, admin email, anyone can
 * register, default role) are never changed by an AI.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Redactor;
use Concierge\Audit\Snapshot;

$never = ['siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role', 'active_plugins', 'template', 'stylesheet', 'db_version', 'initial_db_version', 'wp_user_roles', 'cron', 'rewrite_rules', 'recovery_mode_email_last_sent', 'auto_update_core_dev', 'auto_update_core_minor', 'auto_update_core_major'];

/** name => [label, type, group] */
$known = static function (): array {
    return [
        'blogname' => ['Site title', 'string', 'general'],
        'blogdescription' => ['Tagline', 'string', 'general'],
        'timezone_string' => ['Timezone (e.g. Europe/Rome)', 'string', 'general'],
        'date_format' => ['Date format', 'string', 'general'],
        'time_format' => ['Time format', 'string', 'general'],
        'start_of_week' => ['Week starts on (0 = Sunday)', 'integer', 'general'],
        'WPLANG' => ['Site language (locale, empty for English)', 'string', 'general'],
        'show_on_front' => ['Homepage shows: posts or page', 'string', 'reading'],
        'page_on_front' => ['Homepage page id', 'integer', 'reading'],
        'page_for_posts' => ['Posts page id', 'integer', 'reading'],
        'posts_per_page' => ['Posts per page', 'integer', 'reading'],
        'posts_per_rss' => ['Items in feeds', 'integer', 'reading'],
        'rss_use_excerpt' => ['Feeds show excerpts (1) or full text (0)', 'integer', 'reading'],
        'blog_public' => ['Search engines may index (1) or not (0)', 'integer', 'reading'],
        'default_category' => ['Default post category id', 'integer', 'writing'],
        'default_post_format' => ['Default post format', 'string', 'writing'],
        'default_comment_status' => ['New posts allow comments: open or closed', 'string', 'discussion'],
        'default_ping_status' => ['Pingbacks: open or closed', 'string', 'discussion'],
        'comment_moderation' => ['Hold every comment for moderation (1/0)', 'integer', 'discussion'],
        'comment_previously_approved' => ['Approve authors already approved once (1/0)', 'integer', 'discussion'],
        'comment_registration' => ['Only signed-in users comment (1/0)', 'integer', 'discussion'],
        'close_comments_for_old_posts' => ['Close comments on old posts (1/0)', 'integer', 'discussion'],
        'close_comments_days_old' => ['…after this many days', 'integer', 'discussion'],
        'thread_comments' => ['Threaded comments (1/0)', 'integer', 'discussion'],
        'page_comments' => ['Split comments into pages (1/0)', 'integer', 'discussion'],
        'comments_per_page' => ['Comments per page', 'integer', 'discussion'],
        'comments_notify' => ['Email authors about comments (1/0)', 'integer', 'discussion'],
        'moderation_notify' => ['Email admins about held comments (1/0)', 'integer', 'discussion'],
        'show_avatars' => ['Show avatars (1/0)', 'integer', 'discussion'],
        'thumbnail_size_w' => ['Thumbnail width', 'integer', 'media'],
        'thumbnail_size_h' => ['Thumbnail height', 'integer', 'media'],
        'thumbnail_crop' => ['Crop thumbnails (1/0)', 'integer', 'media'],
        'medium_size_w' => ['Medium width', 'integer', 'media'],
        'medium_size_h' => ['Medium height', 'integer', 'media'],
        'large_size_w' => ['Large width', 'integer', 'media'],
        'large_size_h' => ['Large height', 'integer', 'media'],
        'uploads_use_yearmonth_folders' => ['Uploads in year/month folders (1/0)', 'integer', 'media'],
        'wp_page_for_privacy_policy' => ['Privacy policy page id', 'integer', 'privacy'],
        'permalink_structure' => ['Permalink structure (change with permalinks_update)', 'string', 'permalinks'],
    ];
};

/** Registered settings other plugins expose to REST, minus anything secret. */
$registered = static function () use ($never): array {
    $out = [];
    foreach (get_registered_settings() as $name => $args) {
        if (empty($args['show_in_rest']) || in_array($name, $never, true) || Redactor::is_secret_key((string) $name)) {
            continue;
        }
        $out[$name] = [(string) ($args['description'] ?? $args['label'] ?? $name), (string) ($args['type'] ?? 'string'), (string) ($args['group'] ?? 'plugins')];
    }
    return $out;
};

return [
    'settings-get' => [
        'label' => 'Read settings',
        'description' => 'Site settings with their current values, by group: general, reading, writing, discussion, media, privacy, permalinks, and settings plugins expose.',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'manage_options',
        'input' => ['group' => ['type' => 'string', 'description' => 'Only one group.']],
        'execute' => static function (array $in) use ($known, $registered): array {
            $out = [];
            foreach ($known() + $registered() as $name => [$label, $type, $group]) {
                if (!empty($in['group']) && $group !== $in['group']) {
                    continue;
                }
                $out[$group][$name] = ['value' => get_option($name), 'about' => $label];
            }
            return ['settings' => $out];
        },
    ],

    'settings-update' => [
        'label' => 'Change settings',
        'description' => 'Changes site settings by name ({"blogname": "…", "posts_per_page": 12}). The site address, admin email, open registration and default role cannot be changed here. Returns before and after for each.',
        'scope' => 'site:manage',
        'capability' => 'manage_options',
        'input' => ['settings' => ['type' => 'object']],
        'required' => ['settings'],
        'execute' => static function (array $in) use ($known, $registered, $never): array|WP_Error {
            $allowed = $known() + $registered();
            $changes = [];
            foreach ((array) $in['settings'] as $name => $value) {
                $name = (string) $name;
                if (in_array($name, $never, true) || !isset($allowed[$name])) {
                    return new WP_Error('forbidden_setting', sprintf('"%s" cannot be changed here. Readable settings: see settings_get.', $name), ['status' => 403]);
                }
                if ($name === 'permalink_structure') {
                    return new WP_Error('use_permalinks_update', 'Use permalinks_update for the permalink structure.', ['status' => 400]);
                }
                if ($allowed[$name][1] === 'integer' && !is_numeric($value)) {
                    return new WP_Error('invalid_value', sprintf('"%s" must be a number.', $name), ['status' => 400]);
                }
                if ($name === 'timezone_string' && $value !== '' && !in_array($value, timezone_identifiers_list(), true)) {
                    return new WP_Error('invalid_value', 'timezone_string must be a timezone like Europe/Rome.', ['status' => 400]);
                }
                if ($name === 'show_on_front' && !in_array($value, ['posts', 'page'], true)) {
                    return new WP_Error('invalid_value', 'show_on_front is "posts" or "page".', ['status' => 400]);
                }
                if (in_array($name, ['page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy'], true) && (int) $value > 0 && get_post_type((int) $value) !== 'page') {
                    return new WP_Error('invalid_value', sprintf('%s must be the id of a page.', $name), ['status' => 400]);
                }
            }
            foreach ((array) $in['settings'] as $name => $value) {
                $before = Snapshot::option((string) $name);
                $value = $allowed[$name][1] === 'integer' ? (int) $value : sanitize_option((string) $name, $value);
                update_option((string) $name, $value);
                $after = Snapshot::option((string) $name);
                ChangeSet::record('option', (string) $name, $before, $after, 'Changed setting ' . $name);
                $changes[$name] = ['before' => $before['value'], 'after' => $after['value']];
            }
            return ['changed' => $changes];
        },
    ],

    'permalinks-update' => [
        'label' => 'Change permalinks',
        'description' => 'Sets the permalink structure (e.g. "/%postname%/", "/%year%/%monthnum%/%postname%/", or "" for plain) and the category and tag bases. Changing it changes every post\'s address: old links keep working only for posts WordPress can redirect.',
        'scope' => 'site:manage',
        'destructive' => true,
        'capability' => 'manage_options',
        'input' => [
            'structure' => ['type' => 'string'],
            'category_base' => ['type' => 'string'],
            'tag_base' => ['type' => 'string'],
        ],
        'required' => ['structure'],
        'execute' => static function (array $in): array|WP_Error {
            global $wp_rewrite;
            $structure = (string) $in['structure'];
            if ($structure !== '' && !str_contains($structure, '%')) {
                return new WP_Error('invalid_value', 'The structure needs at least one tag, like %postname%.', ['status' => 400]);
            }
            $before = ['permalink_structure' => get_option('permalink_structure'), 'category_base' => get_option('category_base'), 'tag_base' => get_option('tag_base')];
            $wp_rewrite->set_permalink_structure($structure === '' ? '' : '/' . trim($structure, '/') . '/');
            if (isset($in['category_base'])) {
                $wp_rewrite->set_category_base(sanitize_title_with_dashes((string) $in['category_base']));
            }
            if (isset($in['tag_base'])) {
                $wp_rewrite->set_tag_base(sanitize_title_with_dashes((string) $in['tag_base']));
            }
            flush_rewrite_rules(false);
            foreach ($before as $name => $value) {
                ChangeSet::record('option', $name, ['exists' => true, 'value' => $value], Snapshot::option($name), 'Changed ' . $name);
            }
            $latest = get_posts(['numberposts' => 1, 'fields' => 'ids']);
            return ['permalink_structure' => get_option('permalink_structure'), 'example' => $latest ? get_permalink((int) $latest[0]) : null];
        },
    ],
];

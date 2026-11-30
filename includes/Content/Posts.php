<?php

/**
 * Posts, pages and custom post types as the tools read and write them.
 *
 * One shape everywhere: summary() for lists, full() for one item. save() is the only way
 * the tools write a post: it checks the user's capabilities per post, the site's rules
 * (protected, post types, draft-only), records the change, and returns what was saved.
 */

declare(strict_types=1);

namespace Concierge\Content;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;
use Concierge\Policy\Guard;
use WP_Error;
use WP_Post;

final class Posts
{
    /**
     * Types shown in REST that are not content: the media library, the editor's internals,
     * menu items (the menu tools edit those) and page builders' own.
     */
    public const INTERNAL = ['attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'nav_menu_item', 'elementor_library', 'e-landing-page', 'e-floating-buttons', 'elementor_snippet', 'elementor_font', 'elementor_icons'];

    /**
     * Post types the tools work with: those shown in REST (what the editor itself uses),
     * without the media library and the editor's internals, narrowed by the settings.
     *
     * @return array<string,\WP_Post_Type>
     */
    public static function types(): array
    {
        $out = [];
        foreach (get_post_types(['show_in_rest' => true], 'objects') as $name => $type) {
            if (in_array($name, self::INTERNAL, true) || !Guard::post_type_allowed($name)) {
                continue;
            }
            $out[$name] = $type;
        }
        // Reusable blocks (patterns) are content too, editable by name.
        $block = get_post_type_object('wp_block');
        if ($block && Guard::post_type_allowed('wp_block')) {
            $out['wp_block'] = $block;
        }
        return $out;
    }

    public static function type_or_error(string $type): \WP_Post_Type|WP_Error
    {
        $types = self::types();
        if (!isset($types[$type])) {
            return new WP_Error('invalid_post_type', sprintf(
                'Unknown or unavailable post type "%s". Available: %s.',
                $type,
                implode(', ', array_keys($types))
            ), ['status' => 400]);
        }
        return $types[$type];
    }

    /** The post, if it exists, is of a type the tools handle, and the user can do $cap with it. */
    public static function find(int $id, string $cap = 'read_post'): WP_Post|WP_Error
    {
        $post = get_post($id);
        if (!$post instanceof WP_Post || $post->post_type === 'revision') {
            return new WP_Error('not_found', sprintf('No content with id %d.', $id), ['status' => 404]);
        }
        if (!isset(self::types()[$post->post_type])) {
            return new WP_Error('invalid_post_type', sprintf('Content %d is a "%s", which these tools do not handle.', $id, $post->post_type), ['status' => 400]);
        }
        if (!current_user_can($cap, $post->ID)) {
            return new WP_Error('forbidden', sprintf('Your account cannot %s content %d.', str_replace('_post', '', $cap), $id), ['status' => 403]);
        }
        return $post;
    }

    /** @return array<string,mixed> */
    public static function summary(WP_Post $post): array
    {
        $out = [
            'id' => $post->ID,
            'type' => $post->post_type,
            'status' => $post->post_status,
            'title' => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'slug' => $post->post_name,
            'link' => get_permalink($post),
            'date' => self::date($post->post_date_gmt, $post->post_date),
            'modified' => self::date($post->post_modified_gmt, $post->post_modified),
            'author' => (int) $post->post_author,
        ];
        if ($post->post_parent) {
            $out['parent'] = (int) $post->post_parent;
        }
        $lang = Languages::of_post($post->ID);
        if ($lang !== null) {
            $out['language'] = $lang;
        }
        if (self::builder($post) !== null) {
            $out['builder'] = self::builder($post);
        }
        return $out;
    }

    /**
     * @param list<string> $include extra sections: meta, terms, revisions
     * @return array<string,mixed>
     */
    public static function full(WP_Post $post, string $format = 'markdown', array $include = []): array
    {
        $out = self::summary($post);
        $type = get_post_type_object($post->post_type);
        $out['excerpt'] = $post->post_excerpt;
        $author = get_userdata((int) $post->post_author);
        $out['author_name'] = $author ? $author->display_name : '';
        if ($type && $type->hierarchical) {
            $out['menu_order'] = (int) $post->menu_order;
        }
        $template = get_page_template_slug($post);
        if ($template) {
            $out['template'] = $template;
        }
        if (post_type_supports($post->post_type, 'comments')) {
            $out['comment_status'] = $post->comment_status;
        }
        if ($post->post_type === 'post') {
            $out['sticky'] = is_sticky($post->ID);
        }
        if ($post->post_password !== '') {
            $out['password_protected'] = true;
        }
        $thumb = (int) get_post_thumbnail_id($post);
        if ($thumb > 0) {
            $out['featured_image'] = [
                'id' => $thumb,
                'url' => wp_get_attachment_image_url($thumb, 'full') ?: '',
                'alt' => (string) get_post_meta($thumb, '_wp_attachment_image_alt', true),
            ];
        }
        $out['terms'] = self::terms($post);

        $builder = self::builder($post);
        $out['format'] = $format;
        $out['content'] = Format::output($post->post_content, $format);
        if ($builder === 'elementor') {
            $out['note'] = 'This page is built with Elementor: the content above is only what Elementor saved as fallback. Edit it with the elementor_* tools.';
        }
        if (in_array('meta', $include, true)) {
            $out['meta'] = Meta::readable($post);
        }
        if (in_array('revisions', $include, true)) {
            $out['revisions'] = count(wp_get_post_revisions($post->ID, ['fields' => 'ids']));
        }
        $proposal = Proposals::pending_for($post->ID);
        if ($proposal > 0) {
            $out['pending_proposal'] = $proposal;
        }
        /** The full representation of a post, for integrations to add to (SEO, ACF…). */
        return apply_filters('concierge_post_full', $out, $post, $include);
    }

    /** @return array<string,list<string>> */
    public static function terms(WP_Post $post): array
    {
        $out = [];
        foreach (get_object_taxonomies($post->post_type, 'objects') as $tax) {
            if (!$tax->show_ui || in_array($tax->name, ['post_format', 'language', 'post_translations'], true)) {
                continue;
            }
            $terms = get_the_terms($post, $tax->name);
            if (is_array($terms) && $terms !== []) {
                $out[$tax->name] = array_map(static fn ($t) => html_entity_decode($t->name, ENT_QUOTES, 'UTF-8'), $terms);
            }
        }
        return $out;
    }

    public static function builder(WP_Post $post): ?string
    {
        if (get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder') {
            return 'elementor';
        }
        return null;
    }

    /**
     * Creates or updates a post from tool input. Fields left out are left alone.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>|WP_Error the saved post (full, markdown) and notices
     */
    public static function save(array $input, ?WP_Post $existing = null): array|WP_Error
    {
        $notices = [];
        $type_name = $existing ? $existing->post_type : (string) ($input['type'] ?? 'post');
        $type = self::type_or_error($type_name);
        if (is_wp_error($type)) {
            return $type;
        }

        if ($existing) {
            $writable = Guard::writable($existing);
            if (is_wp_error($writable)) {
                return $writable;
            }
            if (Guard::draft_only() && in_array($existing->post_status, ['publish', 'future', 'private'], true)) {
                // Published content is never changed directly in draft-only mode: the change
                // goes to a proposal the owner applies.
                return Proposals::propose($existing, $input);
            }
        } elseif (!current_user_can($type->cap->create_posts)) {
            return new WP_Error('forbidden', sprintf('Your account cannot create %s.', $type->labels->name), ['status' => 403]);
        }

        $data = [];
        if ($existing) {
            $data['ID'] = $existing->ID;
        } else {
            $data['post_type'] = $type_name;
            $data['post_status'] = 'draft';
            $data['post_author'] = get_current_user_id();
        }

        foreach (['title' => 'post_title', 'excerpt' => 'post_excerpt', 'slug' => 'post_name', 'menu_order' => 'menu_order', 'comment_status' => 'comment_status'] as $key => $field) {
            if (array_key_exists($key, $input)) {
                $data[$field] = $input[$key];
            }
        }
        if (array_key_exists('password', $input)) {
            $data['post_password'] = (string) $input['password'];
        }

        if (array_key_exists('content', $input)) {
            $content = Format::input((string) $input['content'], (string) ($input['format'] ?? 'auto'), $type_name);
            $mode = (string) ($input['content_mode'] ?? 'replace');
            if ($existing && $mode === 'append') {
                $content = rtrim($existing->post_content) . "\n\n" . $content;
            } elseif ($existing && $mode === 'prepend') {
                $content = $content . "\n\n" . ltrim($existing->post_content);
            }
            $data['post_content'] = $content;
        }

        if (array_key_exists('parent', $input)) {
            $parent = (int) $input['parent'];
            if ($parent > 0 && !get_post($parent)) {
                return new WP_Error('invalid_parent', sprintf('No parent with id %d.', $parent), ['status' => 400]);
            }
            $data['post_parent'] = $parent;
        }

        if (array_key_exists('author', $input)) {
            $author = (int) $input['author'];
            if ($author !== get_current_user_id() && !current_user_can($type->cap->edit_others_posts)) {
                return new WP_Error('forbidden', 'Your account cannot assign content to other authors.', ['status' => 403]);
            }
            if (!get_userdata($author)) {
                return new WP_Error('invalid_author', sprintf('No user with id %d.', $author), ['status' => 400]);
            }
            $data['post_author'] = $author;
        }

        if (array_key_exists('date', $input) && $input['date'] !== '') {
            $time = strtotime((string) $input['date']);
            if ($time === false) {
                return new WP_Error('invalid_date', 'date must be an ISO 8601 date, e.g. 2026-12-01T09:00:00+01:00.', ['status' => 400]);
            }
            $data['post_date_gmt'] = gmdate('Y-m-d H:i:s', $time);
            $data['post_date'] = get_date_from_gmt($data['post_date_gmt']);
            $data['edit_date'] = true;
        }

        if (array_key_exists('status', $input)) {
            $status = (string) $input['status'];
            if (!Guard::status_allowed($status)) {
                $notices[] = sprintf('This site only lets AI save drafts, so the status is "draft", not "%s". A person will publish it.', $status);
                $status = 'draft';
            }
            if (in_array($status, ['publish', 'future', 'private'], true) && !current_user_can($type->cap->publish_posts)) {
                return new WP_Error('forbidden', sprintf('Your account cannot publish %s. Save it as "pending" for review.', $type->labels->name), ['status' => 403]);
            }
            if ($status === 'publish' && isset($data['post_date_gmt']) && strtotime($data['post_date_gmt'] . ' UTC') > time()) {
                $status = 'future';
            }
            $data['post_status'] = $status;
        }

        $before = $existing ? Snapshot::post($existing->ID) : null;

        /** Fires before an AI tool writes a post; return a WP_Error from the filter to stop it. */
        $check = apply_filters('concierge_before_write', true, 'post', $data, $existing);
        if (is_wp_error($check)) {
            return $check;
        }

        $id = $existing ? wp_update_post(wp_slash($data), true) : wp_insert_post(wp_slash($data), true);
        if (is_wp_error($id)) {
            return $id;
        }
        $id = (int) $id;

        if (array_key_exists('terms', $input) && is_array($input['terms'])) {
            $result = self::set_terms($id, $type_name, $input['terms']);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        if (array_key_exists('featured_image', $input)) {
            $result = self::set_featured($id, $input['featured_image']);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        if (array_key_exists('template', $input)) {
            update_post_meta($id, '_wp_page_template', sanitize_text_field((string) $input['template']) ?: 'default');
        }
        if (array_key_exists('sticky', $input) && $type_name === 'post') {
            $input['sticky'] ? stick_post($id) : unstick_post($id);
        }
        if (array_key_exists('meta', $input) && is_array($input['meta'])) {
            $result = Meta::update(get_post($id), $input['meta']);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        if (array_key_exists('language', $input) && $input['language'] !== '') {
            $result = Languages::set_post_language($id, (string) $input['language']);
            if (is_wp_error($result)) {
                return $result;
            }
        }

        clean_post_cache($id);
        $post = get_post($id);
        ChangeSet::record('post', $id, $before, Snapshot::post($id), ($existing ? 'Updated' : 'Created') . ' ' . $type_name . ' "' . $post->post_title . '"');

        $out = self::full($post, 'markdown');
        unset($out['content']);
        $out['edit_link'] = get_edit_post_link($id, 'raw');
        if ($notices !== []) {
            $out['notices'] = $notices;
        }
        return $out;
    }

    /**
     * Terms by name or id, per taxonomy. Names that do not exist are created when the user may.
     *
     * @param array<string,mixed> $terms
     */
    public static function set_terms(int $post_id, string $type, array $terms): bool|WP_Error
    {
        foreach ($terms as $taxonomy => $values) {
            $tax = get_taxonomy((string) $taxonomy);
            if (!$tax || !in_array($type, (array) $tax->object_type, true)) {
                return new WP_Error('invalid_taxonomy', sprintf('Taxonomy "%s" does not apply to %s.', $taxonomy, $type), ['status' => 400]);
            }
            if (!current_user_can($tax->cap->assign_terms)) {
                return new WP_Error('forbidden', sprintf('Your account cannot assign %s.', $tax->labels->name), ['status' => 403]);
            }
            $ids = [];
            foreach ((array) $values as $value) {
                if (is_int($value) || ctype_digit((string) $value)) {
                    $term = get_term((int) $value, $tax->name);
                } else {
                    $term = get_term_by('name', (string) $value, $tax->name) ?: get_term_by('slug', sanitize_title((string) $value), $tax->name);
                }
                if (!$term || is_wp_error($term)) {
                    if (is_int($value) || ctype_digit((string) $value)) {
                        return new WP_Error('invalid_term', sprintf('No %s with id %s.', $tax->labels->singular_name, $value), ['status' => 400]);
                    }
                    if (!current_user_can($tax->cap->edit_terms)) {
                        return new WP_Error('forbidden', sprintf('"%s" does not exist and your account cannot create %s.', $value, $tax->labels->name), ['status' => 403]);
                    }
                    $created = wp_insert_term((string) $value, $tax->name);
                    if (is_wp_error($created)) {
                        return $created;
                    }
                    $ids[] = (int) $created['term_id'];
                    ChangeSet::record('term', (int) $created['term_id'], null, Snapshot::term((int) $created['term_id']), 'Created ' . $tax->labels->singular_name . ' "' . $value . '"');
                    continue;
                }
                $ids[] = (int) $term->term_id;
            }
            $set = wp_set_object_terms($post_id, $ids, $tax->name);
            if (is_wp_error($set)) {
                return $set;
            }
        }
        return true;
    }

    public static function set_featured(int $post_id, mixed $value): bool|WP_Error
    {
        if ($value === null || $value === 0 || $value === '') {
            delete_post_thumbnail($post_id);
            return true;
        }
        if (is_string($value) && !ctype_digit($value)) {
            $id = Media::sideload($value, $post_id);
            if (is_wp_error($id)) {
                return $id;
            }
        } else {
            $id = (int) $value;
        }
        if (!wp_attachment_is_image($id)) {
            return new WP_Error('invalid_image', sprintf('Media %d is not an image.', $id), ['status' => 400]);
        }
        set_post_thumbnail($post_id, $id);
        return true;
    }

    /**
     * A post date as ISO 8601 in the site's time zone, with its offset. Drafts have no GMT
     * date yet: their local one is read in the site's zone.
     */
    public static function date(string $gmt, string $local): string
    {
        if ($gmt === '' || $gmt === '0000-00-00 00:00:00') {
            if ($local === '' || $local === '0000-00-00 00:00:00') {
                return '';
            }
            return (new \DateTimeImmutable($local, wp_timezone()))->format('c');
        }
        return (string) wp_date('c', (int) strtotime($gmt . ' UTC'));
    }
}

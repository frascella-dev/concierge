<?php

/**
 * Languages with Polylang or WPML: which languages the site has, which items translate
 * each other, and new translations made by the AI (it writes the text; this links the copy,
 * its terms and featured image to the right language).
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Audit\ChangeSet;
use Concierge\Audit\Snapshot;
use Concierge\Content\Duplicator;
use Concierge\Content\Format;
use Concierge\Content\Languages;
use Concierge\Content\Posts;
use Concierge\Policy\Guard;

$language_or_error = static function (string $code): string|WP_Error {
    $codes = array_column(Languages::all(), 'code');
    return in_array($code, $codes, true) ? $code : new WP_Error('invalid_language', sprintf('Unknown language "%s". Languages: %s.', $code, implode(', ', $codes)), ['status' => 400]);
};

$describe_post = static function (int $id): array {
    $post = get_post($id);
    return $post ? ['id' => $id, 'title' => $post->post_title, 'status' => $post->post_status, 'link' => get_permalink($post), 'edit' => get_edit_post_link($id, 'raw')] : ['id' => $id];
};

return [
    'languages-list' => [
        'label' => 'List languages',
        'description' => 'The site\'s languages (code, name, locale, which is the default) and how many items each has, from Polylang or WPML.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => [],
        'execute' => static function (): array {
            $counts = Languages::counts();
            return [
                'provider' => Languages::provider(),
                'languages' => array_map(static fn ($l) => $l + (isset($counts[$l['code']]) ? ['items' => $counts[$l['code']]] : []), Languages::all()),
            ];
        },
    ],

    'translations-get' => [
        'label' => 'Get translations',
        'description' => 'The language of a post, page or term, its translations in the other languages, and which languages are still missing.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => ['post_id' => ['type' => 'integer', 'minimum' => 1], 'term_id' => ['type' => 'integer', 'minimum' => 1]],
        'execute' => static function (array $in) use ($describe_post): array|WP_Error {
            $codes = array_column(Languages::all(), 'code');
            if (!empty($in['term_id'])) {
                $term = get_term((int) $in['term_id']);
                if (!$term instanceof WP_Term) {
                    return new WP_Error('not_found', 'No term with that id.', ['status' => 404]);
                }
                $translations = Languages::term_translations($term->term_id);
                return [
                    'term' => ['id' => $term->term_id, 'name' => $term->name, 'taxonomy' => $term->taxonomy],
                    'translated_taxonomy' => Languages::taxonomy_translated($term->taxonomy),
                    'language' => Languages::of_term($term->term_id),
                    'translations' => array_map(static fn ($id) => ['id' => $id, 'name' => get_term($id)->name ?? ''], $translations),
                    'missing' => array_values(array_diff($codes, array_keys($translations))),
                ];
            }
            if (empty($in['post_id'])) {
                return new WP_Error('invalid_arguments', 'Give post_id or term_id.', ['status' => 400]);
            }
            $post = Posts::find((int) $in['post_id']);
            if (is_wp_error($post)) {
                return $post;
            }
            $translations = Languages::translations($post->ID);
            return [
                'post' => $describe_post($post->ID),
                'language' => Languages::of_post($post->ID),
                'translations' => array_map($describe_post, $translations),
                'missing' => array_values(array_diff($codes, array_keys($translations))),
            ];
        },
    ],

    'language-set' => [
        'label' => 'Set the language',
        'description' => 'Sets which language a post, page or term is written in (for items created without one, or filed under the wrong language).',
        'scope' => 'content:write',
        'idempotent' => true,
        'capability' => static fn (array $in): bool => !empty($in['term_id']) ? current_user_can('edit_term', (int) $in['term_id']) : (get_post((int) ($in['post_id'] ?? 0)) ? current_user_can('edit_post', (int) $in['post_id']) : current_user_can('edit_posts')),
        'input' => ['post_id' => ['type' => 'integer', 'minimum' => 1], 'term_id' => ['type' => 'integer', 'minimum' => 1], 'language' => ['type' => 'string']],
        'required' => ['language'],
        'execute' => static function (array $in) use ($language_or_error): array|WP_Error {
            $code = $language_or_error((string) $in['language']);
            if (is_wp_error($code)) {
                return $code;
            }
            if (!empty($in['term_id'])) {
                $result = Languages::set_term_language((int) $in['term_id'], $code);
                return is_wp_error($result) ? $result : ['term_id' => (int) $in['term_id'], 'language' => Languages::of_term((int) $in['term_id'])];
            }
            $post = Posts::find((int) ($in['post_id'] ?? 0), 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $writable = Guard::check_write($post);
            if (is_wp_error($writable)) {
                return $writable;
            }
            $before = Snapshot::post($post->ID);
            $result = Languages::set_post_language($post->ID, $code);
            if (is_wp_error($result)) {
                return $result;
            }
            ChangeSet::record('post', $post->ID, $before, Snapshot::post($post->ID), sprintf('Language of "%s" set to %s', $post->post_title, $code));
            return ['post_id' => $post->ID, 'language' => Languages::of_post($post->ID)];
        },
    ],

    'translation-create' => [
        'label' => 'Create a translation',
        'description' => 'Creates the translation of a post or page in another language, linked to the original: a draft copy with the same custom fields, page-builder data and featured image, and categories and tags swapped for their translations. Send the translated title and content (Markdown or block markup) — you write the translation; omitted fields stay in the original language for a person to translate.',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => get_post((int) ($in['post_id'] ?? 0)) ? current_user_can('read_post', (int) $in['post_id']) && current_user_can('edit_posts') : current_user_can('edit_posts'),
        'input' => [
            'post_id' => Schema::id('original post'),
            'language' => ['type' => 'string', 'description' => 'Target language code (see languages_list).'],
            'title' => ['type' => 'string'],
            'content' => ['type' => 'string'],
            'excerpt' => ['type' => 'string'],
            'slug' => ['type' => 'string'],
            'status' => ['type' => 'string', 'enum' => ['draft', 'pending', 'publish'], 'default' => 'draft'],
        ],
        'required' => ['post_id', 'language'],
        'execute' => static function (array $in) use ($language_or_error, $describe_post): array|WP_Error {
            $code = $language_or_error((string) $in['language']);
            if (is_wp_error($code)) {
                return $code;
            }
            $source = Posts::find((int) $in['post_id']);
            if (is_wp_error($source)) {
                return $source;
            }
            if (Languages::of_post($source->ID) === $code) {
                return new WP_Error('same_language', sprintf('"%s" is already in %s.', $source->post_title, $code), ['status' => 400]);
            }
            $existing = Languages::post_in($source->ID, $code);
            if ($existing) {
                return new WP_Error('already_translated', sprintf('It already has a %s translation: post %d. Edit that one with content_update.', $code, $existing), ['status' => 409, 'post_id' => $existing]);
            }
            $status = (string) $in['status'];
            $notices = [];
            if (!Guard::status_allowed($status)) {
                $status = 'draft';
                $notices[] = 'This site only lets AI create drafts: saved as a draft.';
            }
            $id = Duplicator::duplicate($source, ['status' => 'draft', 'title' => $in['title'] ?? $source->post_title, 'language' => $code]);
            if (is_wp_error($id)) {
                return $id;
            }
            $linked = Languages::link($source->ID, $id, $code);
            if (is_wp_error($linked)) {
                return $linked;
            }

            // Terms: the target language's translation of each, or left out.
            $untranslated = [];
            foreach (get_object_taxonomies($source->post_type) as $taxonomy) {
                if (!Languages::taxonomy_translated($taxonomy)) {
                    continue;
                }
                $ids = [];
                foreach (wp_get_object_terms($source->ID, $taxonomy, ['fields' => 'all']) as $term) {
                    $translated = Languages::term_translations($term->term_id)[$code] ?? null;
                    if ($translated) {
                        $ids[] = (int) $translated;
                    } else {
                        $untranslated[] = ['id' => $term->term_id, 'name' => $term->name, 'taxonomy' => $taxonomy];
                    }
                }
                wp_set_object_terms($id, $ids, $taxonomy);
            }

            $update = ['ID' => $id];
            if (isset($in['content'])) {
                $update['post_content'] = Format::input((string) $in['content'], 'auto', $source->post_type);
            }
            if (isset($in['excerpt'])) {
                $update['post_excerpt'] = (string) $in['excerpt'];
            }
            if (!empty($in['slug'])) {
                $update['post_name'] = sanitize_title((string) $in['slug']);
            }
            if ($source->post_parent) {
                $update['post_parent'] = Languages::post_in($source->post_parent, $code) ?? 0;
            }
            $thumb = (int) get_post_thumbnail_id($source);
            if ($thumb && ($translated_thumb = Languages::post_in($thumb, $code))) {
                set_post_thumbnail($id, $translated_thumb);
            }
            if ($status !== 'draft') {
                $type = get_post_type_object($source->post_type);
                $update['post_status'] = $status === 'publish' && $type && !current_user_can($type->cap->publish_posts) ? 'pending' : $status;
            }
            wp_update_post(wp_slash($update));
            ChangeSet::record('post', $id, null, Snapshot::post($id), sprintf('Translated "%s" into %s', $source->post_title, $code));

            if (!isset($in['content'])) {
                $notices[] = 'The content was copied in the original language: translate it with content_update.';
            }
            if ($untranslated !== []) {
                $notices[] = 'Some categories or tags have no translation in this language and were left out: create them with term_translation_create, then set them with content_update.';
            }
            return [
                'post' => $describe_post($id),
                'language' => Languages::of_post($id),
                'translations' => Languages::translations($id),
                'untranslated_terms' => $untranslated,
                'notices' => $notices,
            ];
        },
    ],

    'term-translation-create' => [
        'label' => 'Translate a category or tag',
        'description' => 'Creates the translation of a category, tag or other translated term in another language, linked to the original (its parent is the parent\'s translation when there is one).',
        'scope' => 'content:write',
        'capability' => 'manage_categories',
        'input' => [
            'term_id' => Schema::id('original term'),
            'language' => ['type' => 'string'],
            'name' => ['type' => 'string', 'minLength' => 1],
            'slug' => ['type' => 'string'],
            'description' => ['type' => 'string'],
        ],
        'required' => ['term_id', 'language', 'name'],
        'execute' => static function (array $in) use ($language_or_error): array|WP_Error {
            $code = $language_or_error((string) $in['language']);
            if (is_wp_error($code)) {
                return $code;
            }
            $term = get_term((int) $in['term_id']);
            if (!$term instanceof WP_Term) {
                return new WP_Error('not_found', 'No term with that id.', ['status' => 404]);
            }
            if (!Languages::taxonomy_translated($term->taxonomy)) {
                return new WP_Error('not_translated', sprintf('Terms of "%s" have no languages on this site.', $term->taxonomy), ['status' => 400]);
            }
            $existing = Languages::term_translations($term->term_id)[$code] ?? null;
            if ($existing) {
                return new WP_Error('already_translated', sprintf('It already has a %s translation: term %d.', $code, $existing), ['status' => 409]);
            }
            $parent = $term->parent ? (Languages::term_translations($term->parent)[$code] ?? 0) : 0;
            $slug = !empty($in['slug']) ? sanitize_title((string) $in['slug']) : sanitize_title((string) $in['name']);
            if (term_exists($slug, $term->taxonomy)) {
                $slug .= '-' . $code;
            }
            $created = wp_insert_term((string) $in['name'], $term->taxonomy, ['slug' => $slug, 'parent' => (int) $parent, 'description' => (string) ($in['description'] ?? '')]);
            if (is_wp_error($created)) {
                return $created;
            }
            $id = (int) $created['term_id'];
            $linked = Languages::set_term_language($id, $code, $term->term_id);
            if (is_wp_error($linked)) {
                return $linked;
            }
            ChangeSet::record('term', $id, null, Snapshot::term($id), sprintf('Translated term "%s" into %s', $term->name, $code));
            return ['id' => $id, 'name' => (string) $in['name'], 'language' => Languages::of_term($id), 'translations' => Languages::term_translations($id)];
        },
    ],
];

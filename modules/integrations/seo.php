<?php

/**
 * SEO, with Yoast SEO or Rank Math: titles, descriptions, keywords, robots, social cards,
 * a plugin-independent audit, redirects and sitemaps.
 *
 * The same field names work with either plugin (Integrations\Seo maps them). Redirect tools
 * exist only when Rank Math's Redirections module or the Redirection plugin is active.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Content\Posts;
use Concierge\Integrations\Seo;
use Concierge\Policy\Guard;

$can_post = static fn (string $cap, mixed $id, string $general): bool => empty($id) || !get_post((int) $id)
    ? current_user_can($general)
    : current_user_can($cap, (int) $id);

/** The item a call is about: a post (id) or a term (term_id), checked and writable if asked. */
$target = static function (array $in, bool $write): array|WP_Error {
    if (!empty($in['term_id'])) {
        $term = get_term((int) $in['term_id']);
        if (!$term instanceof WP_Term) {
            return new WP_Error('not_found', sprintf('No term with id %d.', (int) $in['term_id']), ['status' => 404]);
        }
        $taxonomy = get_taxonomy($term->taxonomy);
        if (!$taxonomy || !$taxonomy->public) {
            return new WP_Error('invalid_taxonomy', sprintf('Terms of "%s" have no SEO settings.', $term->taxonomy), ['status' => 400]);
        }
        if ($write && !current_user_can('edit_term', $term->term_id)) {
            return new WP_Error('forbidden', sprintf('Your account cannot edit term %d.', $term->term_id), ['status' => 403]);
        }
        return ['term', $term->term_id];
    }
    if (empty($in['id'])) {
        return new WP_Error('missing_target', 'Send id (a post, page or product) or term_id (a category, tag or other term).', ['status' => 400]);
    }
    $post = Posts::find((int) $in['id'], $write ? 'edit_post' : 'read_post');
    if (is_wp_error($post)) {
        return $post;
    }
    if ($write) {
        $writable = Guard::check_write($post);
        if (is_wp_error($writable)) {
            return $writable;
        }
    }
    return ['post', $post->ID];
};

$no_plugin = static fn (): WP_Error => new WP_Error('no_seo_plugin', 'This site has no SEO plugin (Yoast SEO or Rank Math): these fields have nowhere to live. seo_audit and sitemap_info still work.', ['status' => 400]);

$fields = [
    'title' => ['type' => ['string', 'null'], 'description' => 'SEO title. May use the plugin\'s variables (Yoast: %%title%% %%sep%% %%sitename%%; Rank Math: %title% %sep% %sitename%). null restores the default template.'],
    'description' => ['type' => ['string', 'null'], 'description' => 'Meta description, ideally 120-160 characters.'],
    'focus_keyword' => ['type' => ['string', 'null'], 'description' => 'The main keyword or keyphrase.'],
    'extra_keywords' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Further keyphrases (Rank Math; Yoast SEO Premium only).'],
    'canonical' => ['type' => ['string', 'null'], 'description' => 'Absolute canonical URL; null removes it.'],
    'noindex' => ['type' => ['boolean', 'null'], 'description' => 'true: hide from search engines; false: index even if the type\'s default says otherwise; null: the default.'],
    'nofollow' => ['type' => ['boolean', 'null'], 'description' => 'Ask search engines not to follow the links on this page.'],
    'og_title' => ['type' => ['string', 'null'], 'description' => 'Title for Facebook, LinkedIn and other Open Graph previews.'],
    'og_description' => ['type' => ['string', 'null']],
    'og_image' => ['type' => ['integer', 'string', 'null'], 'description' => 'Media id or image URL for social previews.'],
    'twitter_title' => ['type' => ['string', 'null']],
    'twitter_description' => ['type' => ['string', 'null']],
    'cornerstone' => ['type' => ['boolean', 'null'], 'description' => 'Mark as cornerstone (Yoast) or pillar (Rank Math) content.'],
    'primary_category' => ['type' => ['integer', 'null'], 'description' => 'Term id of the primary category (or other hierarchical term) among those assigned to the post.'],
];

$tools = [
    'seo-get' => [
        'label' => 'Read SEO settings',
        'description' => 'SEO fields of a post, page, product or term (title, description, focus keyword, canonical, robots, social cards, cornerstone, primary category), the title and description search engines actually see ("effective", templates filled in) and the plugin\'s scores. Send id, ids (up to 50 posts) or term_id.',
        'readonly' => true,
        'capability' => static fn (array $in): bool => !empty($in['term_id']) || !empty($in['ids']) ? current_user_can('edit_posts') : $can_post('read_post', $in['id'] ?? null, 'edit_posts'),
        'input' => [
            'id' => Schema::id(),
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1, 'maxItems' => 50],
            'term_id' => Schema::id('term'),
        ],
        'execute' => static function (array $in) use ($target, $no_plugin): array|WP_Error {
            if (Seo::provider() === null) {
                return $no_plugin();
            }
            if (!empty($in['ids'])) {
                $items = [];
                $errors = [];
                foreach (array_unique(array_map('intval', (array) $in['ids'])) as $id) {
                    $found = $target(['id' => $id], false);
                    if (is_wp_error($found)) {
                        $errors[] = ['id' => $id, 'error' => $found->get_error_message()];
                        continue;
                    }
                    $items[] = Seo::get('post', $id);
                }
                return ['items' => $items, 'errors' => $errors];
            }
            $found = $target($in, false);
            return is_wp_error($found) ? $found : Seo::get($found[0], $found[1]);
        },
    ],

    'seo-update' => [
        'label' => 'Update SEO settings',
        'description' => 'Changes SEO fields of a post, page, product (id) or term (term_id). Send only the fields to change; null resets one to the default. Works the same with Yoast SEO and Rank Math. Returns the new values, the effective title and description, and warnings (too long, keyword missing from the title). Undo with change_revert.',
        'scope' => 'content:write',
        'idempotent' => true,
        'capability' => static fn (array $in): bool => !empty($in['term_id'])
            ? (!get_term((int) $in['term_id']) ? current_user_can('manage_categories') : current_user_can('edit_term', (int) $in['term_id']))
            : $can_post('edit_post', $in['id'] ?? null, 'edit_posts'),
        'input' => ['id' => Schema::id(), 'term_id' => Schema::id('term')] + $fields,
        'execute' => static function (array $in) use ($target, $no_plugin): array|WP_Error {
            if (Seo::provider() === null) {
                return $no_plugin();
            }
            $found = $target($in, true);
            if (is_wp_error($found)) {
                return $found;
            }
            $changes = array_intersect_key($in, array_flip(Seo::FIELDS));
            if ($found[0] === 'term') {
                unset($changes['primary_category']);
            }
            return Seo::update($found[0], $found[1], $changes);
        },
    ],

    'seo-audit' => [
        'label' => 'SEO audit',
        'description' => 'Checks SEO without relying on a plugin. With id: one item\'s title and description length, focus keyword in title, description, slug, first 100 words and subheadings, keyword density, H1s in the content, skipped heading levels, images without alt text, internal and external links, word count, noindex — each check good/improve/problem, plus a score. Without id: scans the most recently updated published items and lists missing descriptions and keywords, duplicate titles, noindexed items, images without alt and thin content.',
        'readonly' => true,
        'capability' => static fn (array $in): bool => $can_post('read_post', $in['id'] ?? null, 'edit_posts'),
        'input' => [
            'id' => Schema::id(),
            'keyword' => ['type' => 'string', 'description' => 'Keyword to check (default: the stored focus keyword).'],
            'post_type' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Types to scan without id (default: all public types).'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50, 'description' => 'How many items to scan without id.'],
        ],
        'execute' => static function (array $in): array|WP_Error {
            if (!empty($in['id'])) {
                $post = Posts::find((int) $in['id'], 'read_post');
                return is_wp_error($post) ? $post : Seo::audit($post, (string) ($in['keyword'] ?? ''));
            }
            $public = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
            $types = !empty($in['post_type']) ? array_values(array_intersect((array) $in['post_type'], $public)) : $public;
            if ($types === []) {
                return new WP_Error('invalid_post_type', 'None of those post types is public. Public types: ' . implode(', ', $public) . '.', ['status' => 400]);
            }
            return Seo::audit_site($types, (int) $in['limit']);
        },
    ],

    'sitemap-info' => [
        'label' => 'Sitemap information',
        'description' => 'Where the XML sitemap is (Yoast SEO, Rank Math or WordPress\'s own), whether it is on, which content types and taxonomies it lists, and whether the site lets search engines index it at all.',
        'readonly' => true,
        'capability' => 'edit_posts',
        'execute' => static fn (array $in): array => Seo::sitemap(),
    ],
];

if (Seo::redirects_provider() !== null) {
    $tools['redirects-list'] = [
        'label' => 'List redirects',
        'description' => 'Redirects managed by Rank Math or the Redirection plugin: source path, target, HTTP code, regex or exact, enabled, hits. Search matches source or target.',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'manage_options',
        'input' => ['search' => ['type' => 'string']] + Schema::paging(20, 100),
        'execute' => static fn (array $in): array|WP_Error => Seo::redirects_list((string) ($in['search'] ?? ''), (int) $in['page'], (int) $in['per_page']),
    ];
    $tools['redirect-create'] = [
        'label' => 'Create a redirect',
        'description' => 'Adds a redirect from a path of this site (like /old-page, or a regex with regex: true) to a target path or URL. code: 301 permanent (default), 302/307 temporary, 308, or 410 gone / 451 (no target). Check redirects_list first to avoid duplicates or chains. Undo with change_revert.',
        'scope' => 'site:manage',
        'capability' => 'manage_options',
        'input' => [
            'source' => ['type' => 'string', 'minLength' => 1],
            'target' => ['type' => 'string', 'description' => 'Path (/new-page) or absolute URL. Not needed for 410 and 451.'],
            'code' => ['type' => 'integer', 'enum' => [301, 302, 307, 308, 410, 451], 'default' => 301],
            'regex' => ['type' => 'boolean', 'default' => false],
        ],
        'required' => ['source'],
        'execute' => static fn (array $in): array|WP_Error => Seo::redirect_create((string) $in['source'], (string) ($in['target'] ?? ''), (int) $in['code'], (bool) $in['regex']),
    ];
    $tools['redirect-delete'] = [
        'label' => 'Delete a redirect',
        'description' => 'Removes a redirect by id (from redirects_list). Undo with change_revert recreates it.',
        'scope' => 'site:manage',
        'destructive' => true,
        'capability' => 'manage_options',
        'input' => ['id' => Schema::id('redirect')],
        'required' => ['id'],
        'execute' => static fn (array $in): array|WP_Error => Seo::redirect_delete((int) $in['id']),
    ];
}

return $tools;

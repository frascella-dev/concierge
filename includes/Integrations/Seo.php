<?php

/**
 * SEO: one vocabulary over Yoast SEO and Rank Math, a plugin-independent audit, redirects
 * (Rank Math's module or the Redirection plugin) and sitemap facts.
 *
 * Fields are the same whichever plugin stores them: title, description, focus_keyword,
 * extra_keywords, canonical, noindex, nofollow, og_title, og_description, og_image,
 * twitter_title, twitter_description, cornerstone, primary_category. Writes go to the
 * plugin's own storage (post or term meta, Yoast's wpseo_taxonomy_meta option) and are
 * recorded for undo.
 */

declare(strict_types=1);

namespace Concierge\Integrations;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Handlers;
use WP_Error;
use WP_Post;
use WP_Term;

final class Seo
{
    /** Text fields stored under one key each, per plugin and object kind. */
    private const KEYS = [
        'yoast' => [
            'post' => [
                'title' => '_yoast_wpseo_title',
                'description' => '_yoast_wpseo_metadesc',
                'focus_keyword' => '_yoast_wpseo_focuskw',
                'canonical' => '_yoast_wpseo_canonical',
                'og_title' => '_yoast_wpseo_opengraph-title',
                'og_description' => '_yoast_wpseo_opengraph-description',
                'twitter_title' => '_yoast_wpseo_twitter-title',
                'twitter_description' => '_yoast_wpseo_twitter-description',
            ],
            'term' => [
                'title' => 'wpseo_title',
                'description' => 'wpseo_desc',
                'focus_keyword' => 'wpseo_focuskw',
                'canonical' => 'wpseo_canonical',
                'og_title' => 'wpseo_opengraph-title',
                'og_description' => 'wpseo_opengraph-description',
                'twitter_title' => 'wpseo_twitter-title',
                'twitter_description' => 'wpseo_twitter-description',
            ],
        ],
        'rankmath' => [
            'post' => [
                'title' => 'rank_math_title',
                'description' => 'rank_math_description',
                'canonical' => 'rank_math_canonical_url',
                'og_title' => 'rank_math_facebook_title',
                'og_description' => 'rank_math_facebook_description',
                'twitter_title' => 'rank_math_twitter_title',
                'twitter_description' => 'rank_math_twitter_description',
            ],
        ],
    ];

    public const FIELDS = ['title', 'description', 'focus_keyword', 'extra_keywords', 'canonical', 'noindex', 'nofollow', 'og_title', 'og_description', 'og_image', 'twitter_title', 'twitter_description', 'cornerstone', 'primary_category'];

    /** Undo for what is not plain meta: Yoast's term data, redirects. */
    public static function boot(): void
    {
        Handlers::extend('seo_yoast_term', [self::class, 'yoast_term_snapshot'], [self::class, 'yoast_term_revert']);
        Handlers::extend('seo_redirect', [self::class, 'redirect_snapshot'], [self::class, 'redirect_revert']);
    }

    /** The SEO plugin in charge: 'yoast', 'rankmath' or null. */
    public static function provider(): ?string
    {
        $provider = null;
        if (defined('WPSEO_VERSION')) {
            $provider = 'yoast';
        } elseif (class_exists('RankMath')) {
            $provider = 'rankmath';
        }
        /** Which SEO plugin Concierge reads and writes when a site has more than one. */
        $provider = apply_filters('concierge_seo_provider', $provider);
        return in_array($provider, ['yoast', 'rankmath'], true) ? $provider : null;
    }

    // ---------------------------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------------------------

    /**
     * Every SEO field of a post or term, the title and description search engines see, and
     * the plugin's scores.
     *
     * @return array<string,mixed>
     */
    public static function get(string $kind, int $id): array
    {
        $provider = self::provider();
        $object = $kind === 'term' ? get_term($id) : get_post($id);
        $out = ['provider' => $provider, 'kind' => $kind, 'id' => $id];
        if ($provider === null || !($object instanceof WP_Post || $object instanceof WP_Term)) {
            return $out;
        }
        $fields = $provider === 'yoast' ? self::yoast_read($kind, $id, $object) : self::rankmath_read($kind, $id, $object);
        $scores = $fields['_scores'];
        unset($fields['_scores']);
        $out += $fields;
        $out['effective'] = self::effective($provider, $object, (string) ($fields['title'] ?? ''), (string) ($fields['description'] ?? ''));
        $out['scores'] = $scores;
        return $out;
    }

    /** @return array<string,mixed> */
    private static function yoast_read(string $kind, int $id, WP_Post|WP_Term $object): array
    {
        if ($kind === 'term') {
            $data = self::yoast_term_data($object instanceof WP_Term ? $object : null);
            $out = [];
            foreach (self::KEYS['yoast']['term'] as $field => $key) {
                $out[$field] = self::nonempty($data[$key] ?? '');
            }
            $out['extra_keywords'] = self::yoast_extra(is_string($data['wpseo_focuskeywords'] ?? null) ? $data['wpseo_focuskeywords'] : '');
            $noindex = (string) ($data['wpseo_noindex'] ?? 'default');
            $out['noindex'] = $noindex === 'noindex' ? true : ($noindex === 'index' ? false : null);
            $out['nofollow'] = null;
            $out['og_image'] = self::image((int) ($data['wpseo_opengraph-image-id'] ?? 0), (string) ($data['wpseo_opengraph-image'] ?? ''));
            $out['cornerstone'] = (string) ($data['wpseo_is_cornerstone'] ?? '') === '1';
            $out['_scores'] = ['seo' => self::score($data['wpseo_linkdex'] ?? ''), 'readability' => self::score($data['wpseo_content_score'] ?? '')];
            return $out;
        }
        $meta = static fn (string $key): string => (string) get_post_meta($id, $key, true);
        $out = [];
        foreach (self::KEYS['yoast']['post'] as $field => $key) {
            $out[$field] = self::nonempty($meta($key));
        }
        $out['extra_keywords'] = self::yoast_extra($meta('_yoast_wpseo_focuskeywords'));
        $noindex = $meta('_yoast_wpseo_meta-robots-noindex');
        $out['noindex'] = $noindex === '1' ? true : ($noindex === '2' ? false : null);
        $out['nofollow'] = $meta('_yoast_wpseo_meta-robots-nofollow') === '1';
        $out['og_image'] = self::image((int) $meta('_yoast_wpseo_opengraph-image-id'), $meta('_yoast_wpseo_opengraph-image'));
        $out['cornerstone'] = $meta('_yoast_wpseo_is_cornerstone') === '1';
        $out['primary_category'] = self::primary_read($object instanceof WP_Post ? $object : null, '_yoast_wpseo_primary_');
        $out['_scores'] = ['seo' => self::score($meta('_yoast_wpseo_linkdex')), 'readability' => self::score($meta('_yoast_wpseo_content_score'))];
        return $out;
    }

    /** @return array<string,mixed> */
    private static function rankmath_read(string $kind, int $id, WP_Post|WP_Term $object): array
    {
        $meta_kind = $kind === 'term' ? 'term' : 'post';
        $meta = static fn (string $key): mixed => get_metadata($meta_kind, $id, $key, true);
        $out = [];
        foreach (self::KEYS['rankmath']['post'] as $field => $key) {
            $out[$field] = self::nonempty((string) $meta($key));
        }
        $keywords = self::split_keywords((string) $meta('rank_math_focus_keyword'));
        $out['focus_keyword'] = $keywords[0] ?? null;
        $out['extra_keywords'] = array_slice($keywords, 1);
        $robots = $meta('rank_math_robots');
        $robots = is_array($robots) ? array_map('strval', $robots) : [];
        $out['noindex'] = in_array('noindex', $robots, true) ? true : (in_array('index', $robots, true) ? false : null);
        $out['nofollow'] = in_array('nofollow', $robots, true);
        $out['og_image'] = self::image((int) $meta('rank_math_facebook_image_id'), (string) $meta('rank_math_facebook_image'));
        $out['cornerstone'] = (string) $meta('rank_math_pillar_content') === 'on';
        if ($kind !== 'term') {
            $out['primary_category'] = self::primary_read($object instanceof WP_Post ? $object : null, 'rank_math_primary_');
            if ((string) $meta('rank_math_twitter_use_facebook') !== 'off') {
                $out['twitter_uses_og'] = true;
            }
        }
        $out['_scores'] = ['seo' => self::score($meta('rank_math_seo_score'))];
        return $out;
    }

    /**
     * Yoast's data for one term (from the wpseo_taxonomy_meta option).
     *
     * @return array<string,mixed>
     */
    private static function yoast_term_data(?WP_Term $term): array
    {
        if ($term === null) {
            return [];
        }
        $all = get_option('wpseo_taxonomy_meta');
        $data = is_array($all) && isset($all[$term->taxonomy][$term->term_id]) && is_array($all[$term->taxonomy][$term->term_id])
            ? $all[$term->taxonomy][$term->term_id]
            : [];
        return $data;
    }

    /** @return list<string> */
    private static function yoast_extra(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            $keyword = is_array($item) ? (string) ($item['keyword'] ?? '') : (string) $item;
            if ($keyword !== '') {
                $out[] = $keyword;
            }
        }
        return $out;
    }

    /** @return array{taxonomy:string,id:int,name:string}|null */
    private static function primary_read(?WP_Post $post, string $prefix): ?array
    {
        if ($post === null) {
            return null;
        }
        foreach (self::primary_taxonomies($post->post_type) as $taxonomy) {
            $term_id = (int) get_post_meta($post->ID, $prefix . $taxonomy, true);
            $term = $term_id > 0 ? get_term($term_id, $taxonomy) : null;
            if ($term instanceof WP_Term) {
                return ['taxonomy' => $taxonomy, 'id' => $term->term_id, 'name' => $term->name];
            }
        }
        return null;
    }

    /**
     * Taxonomies that can have a primary term: hierarchical, public, of this post type.
     *
     * @return list<string>
     */
    private static function primary_taxonomies(string $post_type): array
    {
        $out = [];
        foreach (get_object_taxonomies($post_type, 'objects') as $taxonomy) {
            if ($taxonomy->hierarchical && $taxonomy->public) {
                $out[] = $taxonomy->name;
            }
        }
        return $out;
    }

    /**
     * The title and description search engines see: the custom value, or the plugin's
     * template for that type, with its variables filled in.
     *
     * @return array{title:string|null,description:string|null}
     */
    private static function effective(string $provider, WP_Post|WP_Term $object, string $title, string $description): array
    {
        $suffix = $object instanceof WP_Term ? $object->taxonomy : $object->post_type;
        if ($provider === 'yoast' && class_exists('WPSEO_Options')) {
            $kind = $object instanceof WP_Term ? 'tax-' . $suffix : $suffix;
            $title = $title !== '' ? $title : (string) \WPSEO_Options::get('title-' . $kind, '');
            $description = $description !== '' ? $description : (string) \WPSEO_Options::get('metadesc-' . $kind, '');
        } elseif ($provider === 'rankmath' && class_exists('RankMath\\Helper')) {
            $kind = $object instanceof WP_Term ? 'titles.tax_' . $suffix : 'titles.pt_' . $suffix;
            $title = $title !== '' ? $title : (string) \RankMath\Helper::get_settings($kind . '_title');
            $description = $description !== '' ? $description : (string) \RankMath\Helper::get_settings($kind . '_description');
        }
        if ($title === '') {
            // Both plugins' own defaults.
            $title = $object instanceof WP_Term ? '%term_title% %sep% %sitename%' : '%title% %sep% %sitename%';
        }
        return [
            'title' => self::nonempty(self::replace_vars($provider, $title, $object)),
            'description' => self::nonempty(self::replace_vars($provider, $description, $object)),
        ];
    }

    /** Fills a template's variables with the plugin's own engine, or a basic one of ours. */
    private static function replace_vars(string $provider, string $text, WP_Post|WP_Term $object): string
    {
        if ($text === '' || !str_contains($text, '%')) {
            return self::plain($text);
        }
        $out = '';
        try {
            if ($provider === 'yoast' && function_exists('wpseo_replace_vars')) {
                // @phpstan-ignore function.notFound
                $out = (string) wpseo_replace_vars($text, $object);
            } elseif ($provider === 'rankmath' && function_exists('rank_math') && class_exists('RankMath\\Helper')) {
                // Rank Math registers its variables on front-end and admin hooks only.
                // @phpstan-ignore function.notFound
                $variables = rank_math()->variables;
                if (is_object($variables) && method_exists($variables, 'setup')) {
                    $variables->setup();
                    $out = (string) \RankMath\Helper::replace_vars($text, $object);
                }
            }
        } catch (\Throwable $e) {
            unset($e);
            $out = '';
        }
        $out = self::plain($out);
        return $out !== '' && !preg_match('/%%?[a-z_]+%%?/', $out) ? $out : self::basic_vars($provider, $text, $object);
    }

    /** The common variables of both plugins (%%title%% and %title% alike), the rest dropped. */
    private static function basic_vars(string $provider, string $text, WP_Post|WP_Term $object): string
    {
        $sep = '-';
        if ($provider === 'rankmath' && class_exists('RankMath\\Helper')) {
            $sep = (string) (\RankMath\Helper::get_settings('titles.title_separator') ?: '-');
        }
        $post = $object instanceof WP_Post ? $object : null;
        $term = $object instanceof WP_Term ? $object : null;
        $excerpt = $post ? ($post->post_excerpt !== '' ? $post->post_excerpt : wp_trim_words(strip_shortcodes((string) $post->post_content), 30, '')) : '';
        $values = [
            'title' => $post ? get_the_title($post) : ($term ? $term->name : ''),
            'term_title' => $term ? $term->name : '',
            'term' => $term ? $term->name : '',
            'term_description' => $term ? $term->description : '',
            'category_description' => $term ? $term->description : '',
            'tag_description' => $term ? $term->description : '',
            'excerpt' => $excerpt,
            'excerpt_only' => $post ? $post->post_excerpt : '',
            'sitename' => (string) get_bloginfo('name'),
            'sitedesc' => (string) get_bloginfo('description'),
            'sep' => $sep,
            'page' => '',
        ];
        $text = (string) preg_replace_callback(
            '/%%([a-z_]+)%%|%([a-z_]+)(?:\([^)]*\))?%/',
            static fn (array $m): string => $values[$m[1] !== '' ? $m[1] : ($m[2] ?? '')] ?? '',
            $text
        );
        $text = self::plain($text);
        // A separator left at either end (a variable was empty) reads badly.
        return trim($text, " \t\n" . $sep);
    }

    // ---------------------------------------------------------------------------------
    // Writing
    // ---------------------------------------------------------------------------------

    /**
     * Applies some fields (missing keys are left alone; null clears a field) and records undo.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>|WP_Error
     */
    public static function update(string $kind, int $id, array $changes): array|WP_Error
    {
        $provider = self::provider();
        if ($provider === null) {
            return new WP_Error('no_seo_plugin', 'This site has no SEO plugin (Yoast SEO or Rank Math) to store these fields in.', ['status' => 400]);
        }
        $object = $kind === 'term' ? get_term($id) : get_post($id);
        if (!($object instanceof WP_Post || $object instanceof WP_Term)) {
            return new WP_Error('not_found', sprintf('No %s with id %d.', $kind, $id), ['status' => 404]);
        }
        $changes = array_intersect_key($changes, array_flip(self::FIELDS));
        if ($changes === []) {
            return new WP_Error('nothing_to_change', 'Send at least one SEO field to change.', ['status' => 400]);
        }
        $clean = self::sanitize($changes, $object);
        if (is_wp_error($clean)) {
            return $clean;
        }
        [$values, $warnings] = $clean;

        $label = $object instanceof WP_Term ? $object->name : $object->post_title;
        $summary = sprintf('Changed SEO (%s) of "%s"', implode(', ', array_keys($values)), $label);

        if ($provider === 'yoast' && $object instanceof WP_Term) {
            self::yoast_term_write($object, $values, $warnings, $summary);
        } else {
            $writes = $provider === 'yoast' ? self::yoast_post_writes($id, $values, $warnings) : self::rankmath_writes($kind, $id, $values);
            self::meta_write($kind === 'term' ? 'term' : 'post', $id, $writes, $summary);
        }

        $seo = self::get($kind, $id);
        $title = (string) ($seo['effective']['title'] ?? '');
        $description = (string) ($seo['effective']['description'] ?? '');
        if ($title !== '' && mb_strlen($title) > 60) {
            $warnings[] = sprintf('The title is %d characters; search engines usually show about 60.', mb_strlen($title));
        }
        if ($description !== '' && mb_strlen($description) > 160) {
            $warnings[] = sprintf('The description is %d characters; search engines usually show about 155-160.', mb_strlen($description));
        } elseif (array_key_exists('description', $values) && $values['description'] !== null && mb_strlen((string) $values['description']) < 50) {
            $warnings[] = 'The description is short: 120-160 characters work best.';
        }
        $keyword = (string) ($seo['focus_keyword'] ?? '');
        if ($keyword !== '' && $title !== '' && mb_stripos($title, $keyword) === false) {
            $warnings[] = sprintf('The focus keyword "%s" is not in the title.', $keyword);
        }
        return ['seo' => $seo, 'changed' => array_keys($values), 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * Validates and normalises the requested fields.
     *
     * @param array<string,mixed> $changes
     * @return array{0:array<string,mixed>,1:list<string>}|WP_Error
     */
    private static function sanitize(array $changes, WP_Post|WP_Term $object): array|WP_Error
    {
        $values = [];
        $warnings = [];
        foreach ($changes as $field => $value) {
            switch ($field) {
                case 'canonical':
                    if ($value === null || $value === '') {
                        $values[$field] = null;
                        break;
                    }
                    $url = esc_url_raw(trim((string) $value), ['http', 'https']);
                    if ($url === '' || !wp_http_validate_url($url)) {
                        return new WP_Error('invalid_canonical', 'canonical must be an absolute http(s) URL, or null to remove it.', ['status' => 400]);
                    }
                    $values[$field] = $url;
                    break;
                case 'noindex':
                case 'nofollow':
                case 'cornerstone':
                    $values[$field] = $value === null ? null : (bool) $value;
                    break;
                case 'extra_keywords':
                    $values[$field] = array_values(array_filter(array_map(static fn ($k): string => sanitize_text_field((string) $k), (array) $value)));
                    break;
                case 'og_image':
                    if ($value === null || $value === '' || $value === 0) {
                        $values[$field] = null;
                        break;
                    }
                    if (is_int($value) || ctype_digit((string) $value)) {
                        $url = wp_get_attachment_image_url((int) $value, 'full');
                        if (!$url) {
                            return new WP_Error('invalid_image', sprintf('Media %d is not an image in the library.', (int) $value), ['status' => 400]);
                        }
                        $values[$field] = ['id' => (int) $value, 'url' => $url];
                        break;
                    }
                    $url = esc_url_raw(trim((string) $value), ['http', 'https']);
                    if ($url === '') {
                        return new WP_Error('invalid_image', 'og_image must be a media id or an image URL.', ['status' => 400]);
                    }
                    $values[$field] = ['id' => attachment_url_to_postid($url), 'url' => $url];
                    break;
                case 'primary_category':
                    if (!$object instanceof WP_Post) {
                        return new WP_Error('invalid_field', 'primary_category applies to posts, not to terms.', ['status' => 400]);
                    }
                    if ($value === null || $value === 0) {
                        $values[$field] = null;
                        break;
                    }
                    $term = get_term((int) $value);
                    if (!$term instanceof WP_Term || !in_array($term->taxonomy, self::primary_taxonomies($object->post_type), true)) {
                        return new WP_Error('invalid_term', sprintf('Term %d is not a category (or other hierarchical taxonomy) of this %s.', (int) $value, $object->post_type), ['status' => 400]);
                    }
                    if (!has_term($term->term_id, $term->taxonomy, $object)) {
                        return new WP_Error('term_not_assigned', sprintf('"%s" is not assigned to this item: add it first (content_update terms), then make it primary.', $term->name), ['status' => 400]);
                    }
                    $values[$field] = $term;
                    break;
                case 'description':
                case 'og_description':
                case 'twitter_description':
                    $values[$field] = $value === null ? null : self::nonempty(sanitize_textarea_field((string) $value));
                    break;
                default:
                    $values[$field] = $value === null ? null : self::nonempty(sanitize_text_field((string) $value));
            }
        }
        return [$values, $warnings];
    }

    /**
     * Post meta writes for Yoast: key => value (null deletes).
     *
     * @param array<string,mixed> $values
     * @param list<string> $warnings
     * @return array<string,mixed>
     */
    private static function yoast_post_writes(int $id, array $values, array &$warnings): array
    {
        $writes = [];
        foreach ($values as $field => $value) {
            if (isset(self::KEYS['yoast']['post'][$field])) {
                $writes[self::KEYS['yoast']['post'][$field]] = $value;
                continue;
            }
            switch ($field) {
                case 'noindex':
                    $writes['_yoast_wpseo_meta-robots-noindex'] = $value === null ? null : ($value ? '1' : '2');
                    break;
                case 'nofollow':
                    $writes['_yoast_wpseo_meta-robots-nofollow'] = $value ? '1' : null;
                    break;
                case 'cornerstone':
                    $writes['_yoast_wpseo_is_cornerstone'] = $value ? '1' : null;
                    break;
                case 'og_image':
                    $writes['_yoast_wpseo_opengraph-image'] = $value['url'] ?? null;
                    $writes['_yoast_wpseo_opengraph-image-id'] = !empty($value['id']) ? (string) $value['id'] : null;
                    break;
                case 'primary_category':
                    $post = get_post($id);
                    foreach (self::primary_taxonomies($post instanceof WP_Post ? $post->post_type : 'post') as $taxonomy) {
                        if ($value === null || $value->taxonomy === $taxonomy) {
                            $writes['_yoast_wpseo_primary_' . $taxonomy] = $value === null ? null : (string) $value->term_id;
                        }
                    }
                    break;
                case 'extra_keywords':
                    if (!defined('WPSEO_PREMIUM_VERSION')) {
                        $warnings[] = 'Extra keyphrases need Yoast SEO Premium: extra_keywords was not saved.';
                        break;
                    }
                    $writes['_yoast_wpseo_focuskeywords'] = $value === [] ? null : (string) wp_json_encode(array_map(static fn (string $k): array => ['keyword' => $k, 'score' => 0], (array) $value));
                    break;
            }
        }
        return $writes;
    }

    /**
     * Meta writes for Rank Math (posts and terms share the keys).
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private static function rankmath_writes(string $kind, int $id, array $values): array
    {
        $meta_kind = $kind === 'term' ? 'term' : 'post';
        $writes = [];
        foreach ($values as $field => $value) {
            if (isset(self::KEYS['rankmath']['post'][$field])) {
                $writes[self::KEYS['rankmath']['post'][$field]] = $value;
                if (in_array($field, ['twitter_title', 'twitter_description'], true) && $value !== null) {
                    // Rank Math copies the Facebook fields to Twitter unless told otherwise.
                    $writes['rank_math_twitter_use_facebook'] = 'off';
                }
            }
        }
        if (array_key_exists('focus_keyword', $values) || array_key_exists('extra_keywords', $values)) {
            $current = self::split_keywords((string) get_metadata($meta_kind, $id, 'rank_math_focus_keyword', true));
            $focus = array_key_exists('focus_keyword', $values) ? $values['focus_keyword'] : ($current[0] ?? null);
            $extra = array_key_exists('extra_keywords', $values) ? (array) $values['extra_keywords'] : array_slice($current, 1);
            $all = array_values(array_filter(array_merge([(string) $focus], $extra), static fn ($k): bool => $k !== ''));
            $writes['rank_math_focus_keyword'] = $all === [] ? null : implode(',', $all);
        }
        if (array_key_exists('noindex', $values) || array_key_exists('nofollow', $values)) {
            $robots = get_metadata($meta_kind, $id, 'rank_math_robots', true);
            $robots = is_array($robots) ? array_values(array_map('strval', $robots)) : [];
            if (array_key_exists('noindex', $values)) {
                $robots = array_values(array_diff($robots, ['index', 'noindex']));
                if ($values['noindex'] !== null) {
                    array_unshift($robots, $values['noindex'] ? 'noindex' : 'index');
                }
            }
            if (array_key_exists('nofollow', $values)) {
                $robots = array_values(array_diff($robots, ['nofollow']));
                if ($values['nofollow']) {
                    $robots[] = 'nofollow';
                }
            }
            $writes['rank_math_robots'] = $robots === [] ? null : $robots;
        }
        if (array_key_exists('og_image', $values)) {
            $image = $values['og_image'];
            $writes['rank_math_facebook_image'] = $image['url'] ?? null;
            $writes['rank_math_facebook_image_id'] = !empty($image['id']) ? (string) $image['id'] : null;
        }
        if (array_key_exists('cornerstone', $values)) {
            $writes['rank_math_pillar_content'] = $values['cornerstone'] ? 'on' : null;
        }
        if (array_key_exists('primary_category', $values) && $kind !== 'term') {
            $value = $values['primary_category'];
            $post = get_post($id);
            foreach (self::primary_taxonomies($post instanceof WP_Post ? $post->post_type : 'post') as $taxonomy) {
                if ($value === null || $value->taxonomy === $taxonomy) {
                    $writes['rank_math_primary_' . $taxonomy] = $value === null ? null : (string) $value->term_id;
                }
            }
        }
        return $writes;
    }

    /**
     * Writes meta keys (null deletes) and records one undoable change.
     *
     * @param array<string,mixed> $writes
     */
    private static function meta_write(string $kind, int $id, array $writes, string $summary): void
    {
        if ($writes === []) {
            return;
        }
        $keys = array_keys($writes);
        $before = Handlers::meta_values($kind, $id, $keys);
        foreach ($writes as $key => $value) {
            if ($value === null) {
                delete_metadata($kind, $id, $key);
            } else {
                update_metadata($kind, $id, $key, wp_slash($value));
            }
        }
        if ($kind === 'post') {
            clean_post_cache($id);
        }
        $after = Handlers::meta_values($kind, $id, $keys);
        if ($before !== $after) {
            ChangeSet::record('meta', Handlers::meta_ref($kind, $id, $keys), $before, $after, $summary);
        }
    }

    /**
     * Yoast keeps term SEO in one option, validated by its own class: merge, save, rebuild
     * the term's indexable (the front end reads that).
     *
     * @param array<string,mixed> $values
     * @param list<string> $warnings
     */
    private static function yoast_term_write(WP_Term $term, array $values, array &$warnings, string $summary): void
    {
        $data = self::yoast_term_data($term);
        $before = $data;
        foreach ($values as $field => $value) {
            if (isset(self::KEYS['yoast']['term'][$field])) {
                $data[self::KEYS['yoast']['term'][$field]] = $value ?? '';
                continue;
            }
            switch ($field) {
                case 'noindex':
                    $data['wpseo_noindex'] = $value === null ? 'default' : ($value ? 'noindex' : 'index');
                    break;
                case 'cornerstone':
                    $data['wpseo_is_cornerstone'] = $value ? '1' : '0';
                    break;
                case 'og_image':
                    $data['wpseo_opengraph-image'] = $value['url'] ?? '';
                    $data['wpseo_opengraph-image-id'] = !empty($value['id']) ? (string) $value['id'] : '';
                    break;
                case 'nofollow':
                    $warnings[] = 'Yoast SEO has no nofollow setting for terms: nofollow was not saved.';
                    break;
                case 'extra_keywords':
                    $warnings[] = 'Extra keyphrases for terms need Yoast SEO Premium: extra_keywords was not saved.';
                    break;
            }
        }
        self::yoast_term_put($term, $data);
        $after = self::yoast_term_data($term);
        if ($before !== $after) {
            ChangeSet::record('seo_yoast_term', $term->taxonomy . ':' . $term->term_id, $before, $after, $summary);
        }
    }

    /** @param array<string,mixed> $data */
    private static function yoast_term_put(WP_Term $term, array $data): void
    {
        if (class_exists('WPSEO_Taxonomy_Meta')) {
            // Yoast validates the whole entry and drops what it is not sent: send all of it.
            \WPSEO_Taxonomy_Meta::set_values($term->term_id, $term->taxonomy, $data);
        } else {
            $all = get_option('wpseo_taxonomy_meta');
            $all = is_array($all) ? $all : [];
            $all[$term->taxonomy][$term->term_id] = $data;
            update_option('wpseo_taxonomy_meta', $all);
        }
        self::yoast_rebuild_term($term->term_id);
    }

    private static function yoast_rebuild_term(int $term_id): void
    {
        if (!function_exists('YoastSEO')) {
            return;
        }
        try {
            // @phpstan-ignore function.notFound
            YoastSEO()->classes->get('Yoast\\WP\\SEO\\Integrations\\Watchers\\Indexable_Term_Watcher')->build_indexable($term_id);
        } catch (\Throwable $e) {
            unset($e); // The indexable is rebuilt the next time the term is saved.
        }
    }

    /** @return array<string,mixed>|null */
    public static function yoast_term_snapshot(string $ref): ?array
    {
        [$taxonomy, $term_id] = array_pad(explode(':', $ref, 2), 2, '');
        $term = get_term((int) $term_id, $taxonomy);
        return $term instanceof WP_Term ? self::yoast_term_data($term) : null;
    }

    public static function yoast_term_revert(string $ref, mixed $before): bool|WP_Error
    {
        [$taxonomy, $term_id] = array_pad(explode(':', $ref, 2), 2, '');
        $term = get_term((int) $term_id, $taxonomy);
        if (!$term instanceof WP_Term) {
            return new WP_Error('not_found', 'The term no longer exists.');
        }
        if (!current_user_can('edit_term', $term->term_id)) {
            return new WP_Error('forbidden', 'Your account cannot edit this term.');
        }
        self::yoast_term_put($term, is_array($before) ? $before : []);
        return true;
    }

    // ---------------------------------------------------------------------------------
    // Audit (plugin-independent)
    // ---------------------------------------------------------------------------------

    /**
     * Checks one item the way an SEO plugin would, from its stored HTML.
     *
     * @return array<string,mixed>
     */
    public static function audit(WP_Post $post, string $keyword = ''): array
    {
        $seo = self::provider() !== null ? self::get('post', $post->ID) : [];
        $keyword = trim($keyword !== '' ? $keyword : (string) ($seo['focus_keyword'] ?? ''));
        $title = (string) ($seo['effective']['title'] ?? '');
        if ($title === '') {
            $title = self::plain(get_the_title($post) . ' - ' . get_bloginfo('name'));
        }
        $description = (string) ($seo['effective']['description'] ?? '');
        $stats = self::analyse((string) $post->post_content);
        $text = $stats['text'];
        unset($stats['text']);

        $checks = [];
        $add = static function (string $id, string $status, string $message) use (&$checks): void {
            $checks[] = ['id' => $id, 'status' => $status, 'message' => $message];
        };

        $length = mb_strlen($title);
        $add('title_length', $length >= 30 && $length <= 60 ? 'good' : 'improve', sprintf('Title is %d characters (aim for 30-60): "%s".', $length, $title));
        $length = mb_strlen($description);
        if ($description === '') {
            $add('description', 'problem', 'No meta description: search engines will pick a snippet themselves.');
        } else {
            $add('description_length', $length >= 120 && $length <= 160 ? 'good' : 'improve', sprintf('Meta description is %d characters (aim for 120-160).', $length));
        }

        if ($keyword === '') {
            $add('focus_keyword', 'improve', 'No focus keyword: set one (seo_update) or pass keyword to check it.');
        } else {
            $in = static fn (string $haystack): bool => $haystack !== '' && mb_stripos($haystack, $keyword) !== false;
            $add('keyword_in_title', $in($title) ? 'good' : 'problem', sprintf('Focus keyword "%s" %s the title.', $keyword, $in($title) ? 'is in' : 'is not in'));
            $add('keyword_in_description', $in($description) ? 'good' : 'improve', sprintf('Focus keyword %s the meta description.', $in($description) ? 'is in' : 'is not in'));
            $slug_ok = str_contains((string) $post->post_name, sanitize_title($keyword));
            $add('keyword_in_slug', $slug_ok ? 'good' : 'improve', sprintf('Focus keyword %s the URL slug "%s".', $slug_ok ? 'is in' : 'is not in', $post->post_name));
            $opening = implode(' ', array_slice(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 100));
            $add('keyword_in_intro', $in($opening) ? 'good' : 'improve', sprintf('Focus keyword %s the first 100 words.', $in($opening) ? 'appears in' : 'does not appear in'));
            $in_heading = array_filter($stats['headings'], static fn (array $h): bool => $h['level'] > 1 && mb_stripos($h['text'], $keyword) !== false);
            $add('keyword_in_subheadings', $in_heading !== [] ? 'good' : 'improve', sprintf('Focus keyword is in %d subheading(s).', count($in_heading)));
            $occurrences = substr_count(mb_strtolower($text), mb_strtolower($keyword));
            $density = $stats['words'] > 0 ? round($occurrences * 100 * max(1, count(preg_split('/\s+/u', $keyword) ?: [])) / $stats['words'], 2) : 0.0;
            $stats['keyword'] = ['keyword' => $keyword, 'occurrences' => $occurrences, 'density_percent' => $density];
            $add('keyword_density', $density >= 0.5 && $density <= 3 ? 'good' : 'improve', sprintf('Keyword density %.2f%% (%d times; aim for 0.5-3%%).', $density, $occurrences));
        }

        $h1 = count(array_filter($stats['headings'], static fn (array $h): bool => $h['level'] === 1));
        $add('h1', $h1 === 0 ? 'good' : 'problem', $h1 === 0 ? 'No H1 in the content (the theme shows the title as H1).' : sprintf('%d H1 heading(s) in the content: the title is already the H1, use H2 and below.', $h1));
        $add('heading_order', $stats['skipped_levels'] === [] ? 'good' : 'improve', $stats['skipped_levels'] === [] ? 'Headings go down one level at a time.' : 'Heading levels are skipped: ' . implode(', ', $stats['skipped_levels']) . '.');
        $add('images_alt', $stats['images_without_alt'] === 0 ? 'good' : 'problem', sprintf('%d of %d image(s) have no alt text.', $stats['images_without_alt'], $stats['images']));
        $add('internal_links', $stats['internal_links'] > 0 ? 'good' : 'improve', sprintf('%d internal link(s).', $stats['internal_links']));
        $add('external_links', $stats['external_links'] > 0 ? 'good' : 'improve', sprintf('%d external link(s).', $stats['external_links']));
        $add('length', $stats['words'] >= 300 ? 'good' : 'improve', sprintf('%d words (300 or more is usually better for articles).', $stats['words']));
        if (($seo['noindex'] ?? null) === true) {
            $add('noindex', 'problem', 'This item is set to noindex: search engines will not list it.');
        }
        if (!get_option('blog_public')) {
            $add('site_hidden', 'problem', 'The whole site asks search engines not to index it (Settings, Reading).');
        }

        $good = count(array_filter($checks, static fn (array $c): bool => $c['status'] === 'good'));
        return [
            'id' => $post->ID,
            'title' => $post->post_title,
            'url' => (string) get_permalink($post),
            'provider' => self::provider(),
            'score' => (int) round($good * 100 / max(1, count($checks))),
            'checks' => $checks,
            'stats' => $stats,
        ];
    }

    /**
     * Problems across recent published items.
     *
     * @param list<string> $post_types
     * @return array<string,mixed>
     */
    public static function audit_site(array $post_types, int $limit): array
    {
        $ids = get_posts([
            'post_type' => $post_types,
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'orderby' => 'modified',
            'order' => 'DESC',
            'fields' => 'ids',
            'suppress_filters' => false,
        ]);
        $provider = self::provider();
        $issues = ['missing_description' => [], 'missing_focus_keyword' => [], 'noindexed' => [], 'images_without_alt' => [], 'thin_content' => [], 'duplicate_titles' => []];
        $titles = [];
        $scanned = 0;
        foreach ($ids as $id) {
            $post = get_post((int) $id);
            if (!$post instanceof WP_Post || !current_user_can('read_post', $post->ID)) {
                continue;
            }
            $scanned++;
            $item = ['id' => $post->ID, 'title' => $post->post_title];
            $seo = $provider !== null ? self::get('post', $post->ID) : [];
            $stats = self::analyse((string) $post->post_content);
            if ($provider !== null && empty($seo['description'])) {
                $issues['missing_description'][] = $item;
            }
            if ($provider !== null && empty($seo['focus_keyword'])) {
                $issues['missing_focus_keyword'][] = $item;
            }
            if (($seo['noindex'] ?? null) === true) {
                $issues['noindexed'][] = $item;
            }
            if ($stats['images_without_alt'] > 0) {
                $issues['images_without_alt'][] = $item + ['images' => $stats['images_without_alt']];
            }
            if ($stats['words'] < 300) {
                $issues['thin_content'][] = $item + ['words' => $stats['words']];
            }
            $title = (string) ($seo['effective']['title'] ?? $post->post_title);
            $titles[mb_strtolower(trim($title))][] = $post->ID;
        }
        foreach ($titles as $title => $group) {
            if (count($group) > 1 && $title !== '') {
                $issues['duplicate_titles'][] = ['title' => $title, 'ids' => $group];
            }
        }
        $counts = array_map('count', $issues);
        foreach ($issues as $key => $list) {
            $issues[$key] = array_slice($list, 0, 25);
        }
        return [
            'provider' => $provider,
            'scanned' => $scanned,
            'counts' => $counts,
            'issues' => $issues,
            'note' => 'Lists show up to 25 items each. Run seo_audit with an id for the details of one item.' . ($provider === null ? ' No SEO plugin: description and keyword checks were skipped.' : ''),
            'site_hidden_from_search_engines' => !get_option('blog_public'),
        ];
    }

    /**
     * Headings, images, links and words of stored post HTML (blocks are not rendered).
     *
     * @return array{words:int,headings:list<array{level:int,text:string}>,skipped_levels:list<string>,images:int,images_without_alt:int,internal_links:int,external_links:int,text:string}
     */
    private static function analyse(string $html): array
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        $headings = [];
        if (preg_match_all('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $headings[] = ['level' => (int) $m[1], 'text' => self::plain($m[2])];
            }
        }
        $skipped = [];
        $previous = 1;
        foreach ($headings as $h) {
            if ($h['level'] > $previous + 1) {
                $skipped[] = sprintf('H%d after H%d ("%s")', $h['level'], $previous, mb_substr($h['text'], 0, 40));
            }
            $previous = $h['level'];
        }
        $images = 0;
        $without_alt = 0;
        if (preg_match_all('/<img\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                $images++;
                if (!preg_match('/\balt\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $tag, $alt) || trim(($alt[2] ?? '') . ($alt[3] ?? '')) === '') {
                    $without_alt++;
                }
            }
        }
        $internal = 0;
        $external = 0;
        $home = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        if (preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']/i', $html, $links)) {
            foreach ($links[1] as $href) {
                $href = trim(html_entity_decode($href));
                if ($href === '' || $href[0] === '#' || preg_match('/^(mailto|tel|javascript):/i', $href)) {
                    continue;
                }
                $host = (string) wp_parse_url($href, PHP_URL_HOST);
                if ($host === '' || strcasecmp($host, $home) === 0) {
                    $internal++;
                } else {
                    $external++;
                }
            }
        }
        $text = self::plain($html);
        return [
            'words' => count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []),
            'headings' => $headings,
            'skipped_levels' => $skipped,
            'images' => $images,
            'images_without_alt' => $without_alt,
            'internal_links' => $internal,
            'external_links' => $external,
            'text' => $text,
        ];
    }

    // ---------------------------------------------------------------------------------
    // Redirects
    // ---------------------------------------------------------------------------------

    /** Where redirects live: 'rankmath' (its Redirections module), 'redirection' (the plugin) or null. */
    public static function redirects_provider(): ?string
    {
        $provider = null;
        if (class_exists('RankMath\\Helper') && class_exists('RankMath\\Redirections\\DB') && \RankMath\Helper::is_module_active('redirections')) {
            $provider = 'rankmath';
        } elseif (class_exists('Red_Item') && class_exists('Red_Group') && function_exists('red_get_options')) {
            $provider = 'redirection';
        }
        /** Which plugin stores redirects when a site has more than one. */
        $provider = apply_filters('concierge_redirects_provider', $provider);
        return in_array($provider, ['rankmath', 'redirection'], true) ? $provider : null;
    }

    /**
     * @return array{items:list<array<string,mixed>>,total:int}|WP_Error
     */
    public static function redirects_list(string $search, int $page, int $per_page): array|WP_Error
    {
        $provider = self::redirects_provider();
        if ($provider === 'rankmath') {
            $result = \RankMath\Redirections\DB::get_redirections(['search' => $search, 'paged' => $page, 'limit' => $per_page, 'status' => 'any']);
            $rows = is_array($result['redirections'] ?? null) ? $result['redirections'] : [];
            return ['items' => array_values(array_map(static fn (array $row): array => self::rankmath_redirect($row, true), $rows)), 'total' => (int) ($result['count'] ?? count($rows))];
        }
        if ($provider === 'redirection') {
            $params = ['page' => $page - 1, 'per_page' => $per_page];
            if ($search !== '') {
                $params['filterBy'] = ['url' => $search];
            }
            $result = \Red_Item::get_filtered($params);
            $items = [];
            foreach ((array) ($result['items'] ?? []) as $json) {
                $items[] = self::redirection_redirect((array) $json, true);
            }
            return ['items' => $items, 'total' => (int) ($result['total'] ?? count($items))];
        }
        return new WP_Error('no_redirects', 'No redirect manager: activate Rank Math\'s Redirections module or the Redirection plugin.', ['status' => 400]);
    }

    /**
     * Normalised Rank Math redirect.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function rankmath_redirect(array $row, bool $with_hits): array
    {
        $sources = maybe_unserialize($row['sources'] ?? []);
        $sources = is_array($sources) ? array_values($sources) : [];
        $first = is_array($sources[0] ?? null) ? $sources[0] : [];
        $out = [
            'id' => (int) ($row['id'] ?? 0),
            'source' => (string) ($first['pattern'] ?? ''),
            'match' => (string) ($first['comparison'] ?? 'exact'),
            'target' => (string) ($row['url_to'] ?? ''),
            'code' => (int) ($row['header_code'] ?? 301),
            'enabled' => ($row['status'] ?? 'active') === 'active',
            'sources' => $sources,
        ];
        if ($with_hits) {
            $out['hits'] = (int) ($row['hits'] ?? 0);
        }
        return $out;
    }

    /**
     * Normalised Redirection-plugin redirect (from Red_Item::to_json()).
     *
     * @param array<string,mixed> $json
     * @return array<string,mixed>
     */
    private static function redirection_redirect(array $json, bool $with_hits): array
    {
        $data = $json['action_data'] ?? null;
        $target = is_array($data) ? (string) ($data['url'] ?? '') : (is_string($data) ? $data : '');
        $out = [
            'id' => (int) ($json['id'] ?? 0),
            'source' => (string) ($json['url'] ?? ''),
            'match' => !empty($json['regex']) ? 'regex' : 'exact',
            'target' => $target,
            'code' => (int) ($json['action_code'] ?? 301),
            'enabled' => (bool) ($json['enabled'] ?? true),
        ];
        if ($with_hits) {
            $out['hits'] = (int) ($json['hits'] ?? 0);
        }
        return $out;
    }

    /**
     * @return array<string,mixed>|WP_Error
     */
    public static function redirect_create(string $source, string $target, int $code, bool $regex): array|WP_Error
    {
        $provider = self::redirects_provider();
        if ($provider === null) {
            return new WP_Error('no_redirects', 'No redirect manager: activate Rank Math\'s Redirections module or the Redirection plugin.', ['status' => 400]);
        }
        $source = trim($source);
        if (!$regex && preg_match('#^https?://#i', $source)) {
            $host = (string) wp_parse_url($source, PHP_URL_HOST);
            if (strcasecmp($host, (string) wp_parse_url(home_url(), PHP_URL_HOST)) !== 0) {
                return new WP_Error('invalid_source', 'The source must be a path on this site (like /old-page), not another domain.', ['status' => 400]);
            }
            $source = (string) wp_parse_url($source, PHP_URL_PATH) . (($query = wp_parse_url($source, PHP_URL_QUERY)) ? '?' . $query : '');
        }
        if (!$regex && !str_starts_with($source, '/')) {
            $source = '/' . $source;
        }
        $gone = in_array($code, [410, 451], true);
        $target = $gone ? '' : trim($target);
        if (!$gone) {
            if ($target === '') {
                return new WP_Error('invalid_target', 'A redirect needs a target URL or path (or code 410 for "gone").', ['status' => 400]);
            }
            $target = str_starts_with($target, '/') ? $target : esc_url_raw($target, ['http', 'https']);
            if ($target === '') {
                return new WP_Error('invalid_target', 'The target must be a path (/new-page) or an http(s) URL.', ['status' => 400]);
            }
            if (!$regex && untrailingslashit($target) === untrailingslashit($source)) {
                return new WP_Error('redirect_loop', 'The source and target are the same: that would loop.', ['status' => 400]);
            }
        }

        if ($provider === 'rankmath') {
            $redirect = \RankMath\Redirections\Redirection::from([
                'sources' => [['pattern' => $regex ? $source : ltrim($source, '/'), 'comparison' => $regex ? 'regex' : 'exact']],
                'url_to' => $gone ? '' : ($target[0] === '/' ? home_url($target) : $target),
                'header_code' => (string) $code,
                'status' => 'active',
            ]);
            if (!$gone && $redirect->is_infinite_loop()) {
                return new WP_Error('redirect_loop', 'The source and target are the same: that would loop.', ['status' => 400]);
            }
            $id = (int) $redirect->save();
            if ($id <= 0) {
                return new WP_Error('redirect_failed', 'Rank Math did not save the redirect (check the source pattern).', ['status' => 400]);
            }
        } else {
            $group = self::redirection_group();
            if ($group <= 0) {
                return new WP_Error('redirect_failed', 'The Redirection plugin has no group to add redirects to: finish its setup first.', ['status' => 400]);
            }
            $item = \Red_Item::create([
                'url' => $source,
                'regex' => $regex ? 1 : 0,
                'match_type' => 'url',
                'action_type' => $gone ? 'error' : 'url',
                'action_code' => $code,
                'action_data' => $gone ? [] : ['url' => $target],
                'group_id' => $group,
            ]);
            if (is_wp_error($item)) {
                return $item;
            }
            $id = (int) $item->get_id();
        }
        $after = self::redirect_snapshot($provider . ':' . $id);
        ChangeSet::record('seo_redirect', $provider . ':' . $id, null, $after, sprintf('Created redirect %s → %s', $source, $gone ? $code : $target));
        return ['provider' => $provider] + ($after ?? ['id' => $id]);
    }

    /** @return array<string,mixed>|WP_Error */
    public static function redirect_delete(int $id): array|WP_Error
    {
        $provider = self::redirects_provider();
        if ($provider === null) {
            return new WP_Error('no_redirects', 'No redirect manager: activate Rank Math\'s Redirections module or the Redirection plugin.', ['status' => 400]);
        }
        $before = self::redirect_snapshot($provider . ':' . $id);
        if ($before === null) {
            return new WP_Error('not_found', sprintf('No redirect %d.', $id), ['status' => 404]);
        }
        self::redirect_remove($provider, $id);
        ChangeSet::record('seo_redirect', $provider . ':' . $id, $before, null, sprintf('Deleted redirect %s', (string) $before['source']));
        return ['deleted' => $id, 'redirect' => $before];
    }

    private static function redirect_remove(string $provider, int $id): void
    {
        if ($provider === 'rankmath') {
            \RankMath\Redirections\DB::delete([$id]);
            return;
        }
        $item = \Red_Item::get_by_id($id);
        if ($item) {
            $item->delete();
        }
    }

    /** The Redirection plugin's default group (the one its settings name, or the first). */
    private static function redirection_group(): int
    {
        // @phpstan-ignore function.notFound
        $options = function_exists('red_get_options') ? (array) red_get_options() : [];
        // @phpstan-ignore class.notFound
        $group = isset($options['last_group_id']) ? \Red_Group::get((int) $options['last_group_id']) : false;
        if ($group) {
            return (int) $group->get_id();
        }
        // @phpstan-ignore class.notFound
        foreach ((array) \Red_Group::get_all() as $candidate) {
            $candidate = (array) $candidate;
            if (!empty($candidate['id'])) {
                return (int) $candidate['id'];
            }
        }
        return 0;
    }

    /**
     * A redirect for undo: its definition, without counters that change with traffic.
     *
     * @return array<string,mixed>|null
     */
    public static function redirect_snapshot(string $ref): ?array
    {
        [$provider, $id] = array_pad(explode(':', $ref, 2), 2, '0');
        $id = (int) $id;
        if ($provider === 'rankmath' && class_exists('RankMath\\Redirections\\DB')) {
            $row = \RankMath\Redirections\DB::get_redirection_by_id($id);
            return is_array($row) ? self::rankmath_redirect($row, false) : null;
        }
        if ($provider === 'redirection' && class_exists('Red_Item')) {
            $item = \Red_Item::get_by_id($id);
            return $item ? self::redirection_redirect((array) $item->to_json(), false) : null;
        }
        return null;
    }

    public static function redirect_revert(string $ref, mixed $before): bool|WP_Error
    {
        if (!current_user_can('manage_options')) {
            return new WP_Error('forbidden', 'Your account cannot manage redirects.');
        }
        [$provider, $id] = array_pad(explode(':', $ref, 2), 2, '0');
        if (self::redirects_provider() !== $provider) {
            return new WP_Error('not_revertable', 'The plugin that held this redirect is no longer active.');
        }
        if (!is_array($before)) {
            // It was created: remove it.
            self::redirect_remove($provider, (int) $id);
            return true;
        }
        if (self::redirect_snapshot($ref) !== null) {
            return true;
        }
        // It was deleted: create it again (with a new id).
        $result = self::redirect_create((string) $before['source'], (string) $before['target'], (int) $before['code'], ($before['match'] ?? 'exact') === 'regex');
        return is_wp_error($result) ? $result : true;
    }

    // ---------------------------------------------------------------------------------
    // Sitemaps
    // ---------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    public static function sitemap(): array
    {
        $provider = self::provider();
        $public_types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        $public_taxonomies = array_values(array_diff(get_taxonomies(['public' => true]), ['post_format']));
        $out = ['provider' => null, 'enabled' => false, 'url' => null, 'post_types' => [], 'taxonomies' => []];

        if ($provider === 'yoast' && class_exists('WPSEO_Options') && \WPSEO_Options::get('enable_xml_sitemap')) {
            $out = [
                'provider' => 'yoast',
                'enabled' => true,
                'url' => home_url('/sitemap_index.xml'),
                'post_types' => array_values(array_filter($public_types, static fn (string $t): bool => !\WPSEO_Options::get('noindex-' . $t, false))),
                'taxonomies' => array_values(array_filter($public_taxonomies, static fn (string $t): bool => !\WPSEO_Options::get('noindex-tax-' . $t, false))),
            ];
        } elseif ($provider === 'rankmath' && class_exists('RankMath\\Helper') && \RankMath\Helper::is_module_active('sitemap')) {
            $out = [
                'provider' => 'rankmath',
                'enabled' => true,
                'url' => home_url('/sitemap_index.xml'),
                'post_types' => array_values(array_filter($public_types, static fn (string $t): bool => \RankMath\Helper::get_settings('sitemap.pt_' . $t . '_sitemap') === 'on')),
                'taxonomies' => array_values(array_filter($public_taxonomies, static fn (string $t): bool => \RankMath\Helper::get_settings('sitemap.tax_' . $t . '_sitemap') === 'on')),
            ];
        } elseif (function_exists('wp_sitemaps_get_server') && wp_sitemaps_get_server()->sitemaps_enabled()) {
            $posts = wp_sitemaps_get_server()->registry->get_provider('posts');
            $taxonomies = wp_sitemaps_get_server()->registry->get_provider('taxonomies');
            $out = [
                'provider' => 'wordpress',
                'enabled' => true,
                'url' => get_sitemap_url('index') ?: null,
                'post_types' => $posts ? array_keys($posts->get_object_subtypes()) : [],
                'taxonomies' => $taxonomies ? array_keys($taxonomies->get_object_subtypes()) : [],
            ];
        }
        $out['search_engines_allowed'] = (bool) get_option('blog_public');
        if (!$out['search_engines_allowed']) {
            $out['note'] = 'Settings, Reading asks search engines not to index this site: sitemaps are not offered to them.';
        }
        return $out;
    }

    // ---------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------

    private static function nonempty(string $value): ?string
    {
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    /** @return list<string> */
    private static function split_keywords(string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $csv)), static fn (string $k): bool => $k !== ''));
    }

    /** @return array{id:int,url:string}|null */
    private static function image(int $id, string $url): ?array
    {
        if ($url === '' && $id > 0) {
            $url = (string) wp_get_attachment_image_url($id, 'full');
        }
        return $url === '' ? null : ['id' => $id, 'url' => $url];
    }

    private static function score(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}

<?php

/**
 * Polylang or WPML behind one small interface: which languages, which language a post is
 * in, and which posts translate each other.
 */

declare(strict_types=1);

namespace Concierge\Content;

use WP_Error;

// WPML is driven through its own filters and actions, which carry its prefix, not ours.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

final class Languages
{
    public static function provider(): ?string
    {
        if (function_exists('pll_languages_list')) {
            return 'polylang';
        }
        if (defined('ICL_SITEPRESS_VERSION')) {
            return 'wpml';
        }
        return null;
    }

    /** @return list<array{code:string,name:string,locale:string,default:bool}> */
    public static function all(): array
    {
        $provider = self::provider();
        if ($provider === 'polylang') {
            $default = (string) pll_default_language();
            $out = [];
            foreach ((array) pll_languages_list(['fields' => '']) as $lang) {
                $out[] = ['code' => (string) $lang->slug, 'name' => (string) $lang->name, 'locale' => (string) $lang->locale, 'default' => $lang->slug === $default];
            }
            return $out;
        }
        if ($provider === 'wpml') {
            $default = (string) apply_filters('wpml_default_language', null);
            $out = [];
            foreach ((array) apply_filters('wpml_active_languages', null, ['skip_missing' => 0]) as $code => $lang) {
                $out[] = ['code' => (string) $code, 'name' => (string) ($lang['translated_name'] ?? $lang['native_name'] ?? $code), 'locale' => (string) ($lang['default_locale'] ?? ''), 'default' => $code === $default];
            }
            return $out;
        }
        return [];
    }

    public static function of_post(int $post_id): ?string
    {
        return match (self::provider()) {
            'polylang' => pll_get_post_language($post_id) ?: null,
            'wpml' => self::wpml_post_language($post_id),
            default => null,
        };
    }

    public static function set_post_language(int $post_id, string $code): bool|WP_Error
    {
        $codes = array_column(self::all(), 'code');
        if (self::provider() === null) {
            return new WP_Error('no_languages', 'This site has no multilingual plugin (Polylang or WPML).', ['status' => 400]);
        }
        if (!in_array($code, $codes, true)) {
            return new WP_Error('invalid_language', sprintf('Unknown language "%s". Languages: %s.', $code, implode(', ', $codes)), ['status' => 400]);
        }
        if (self::provider() === 'polylang') {
            pll_set_post_language($post_id, $code);
            return true;
        }
        $type = 'post_' . get_post_type($post_id);
        $details = apply_filters('wpml_element_language_details', null, ['element_id' => $post_id, 'element_type' => $type]);
        do_action('wpml_set_element_language_details', [
            'element_id' => $post_id,
            'element_type' => $type,
            'trid' => $details->trid ?? false,
            'language_code' => $code,
            'source_language_code' => $details->source_language_code ?? null,
        ]);
        return true;
    }

    /** @return array<string,int> language code → post id */
    public static function translations(int $post_id): array
    {
        if (self::provider() === 'polylang') {
            return array_map('intval', (array) pll_get_post_translations($post_id));
        }
        if (self::provider() === 'wpml') {
            $type = 'post_' . get_post_type($post_id);
            $trid = apply_filters('wpml_element_trid', null, $post_id, $type);
            $out = [];
            foreach ((array) apply_filters('wpml_get_element_translations', null, $trid, $type) as $code => $t) {
                $out[(string) $code] = (int) $t->element_id;
            }
            return $out;
        }
        return [];
    }

    /** Links $post_id as the $code translation of $source_id. */
    public static function link(int $source_id, int $post_id, string $code): bool|WP_Error
    {
        if (self::provider() === 'polylang') {
            pll_set_post_language($post_id, $code);
            $group = self::translations($source_id);
            $group[$code] = $post_id;
            pll_save_post_translations($group);
            return true;
        }
        if (self::provider() === 'wpml') {
            $type = 'post_' . get_post_type($source_id);
            $source = apply_filters('wpml_element_language_details', null, ['element_id' => $source_id, 'element_type' => $type]);
            do_action('wpml_set_element_language_details', [
                'element_id' => $post_id,
                'element_type' => $type,
                'trid' => $source->trid ?? false,
                'language_code' => $code,
                'source_language_code' => $source->language_code ?? null,
            ]);
            return true;
        }
        return new WP_Error('no_languages', 'This site has no multilingual plugin (Polylang or WPML).', ['status' => 400]);
    }

    // ── Terms ──────────────────────────────────────────────────────────────────────────

    /** Whether a taxonomy's terms have languages (categories usually do, formats not). */
    public static function taxonomy_translated(string $taxonomy): bool
    {
        return match (self::provider()) {
            'polylang' => function_exists('pll_is_translated_taxonomy') && pll_is_translated_taxonomy($taxonomy),
            'wpml' => (bool) apply_filters('wpml_is_translated_taxonomy', false, $taxonomy),
            default => false,
        };
    }

    public static function of_term(int $term_id): ?string
    {
        if (self::provider() === 'polylang') {
            return pll_get_term_language($term_id) ?: null;
        }
        if (self::provider() === 'wpml') {
            $term = get_term($term_id);
            if (!$term instanceof \WP_Term) {
                return null;
            }
            $details = apply_filters('wpml_element_language_details', null, ['element_id' => $term->term_taxonomy_id, 'element_type' => 'tax_' . $term->taxonomy]);
            return is_object($details) && !empty($details->language_code) ? (string) $details->language_code : null;
        }
        return null;
    }

    /** @return array<string,int> language code → term id */
    public static function term_translations(int $term_id): array
    {
        if (self::provider() === 'polylang') {
            return array_map('intval', (array) pll_get_term_translations($term_id));
        }
        if (self::provider() === 'wpml') {
            $term = get_term($term_id);
            if (!$term instanceof \WP_Term) {
                return [];
            }
            $type = 'tax_' . $term->taxonomy;
            $trid = apply_filters('wpml_element_trid', null, $term->term_taxonomy_id, $type);
            $out = [];
            foreach ((array) apply_filters('wpml_get_element_translations', null, $trid, $type) as $code => $t) {
                $out[(string) $code] = (int) ($t->term_id ?? 0) ?: (int) $t->element_id;
            }
            return $out;
        }
        return [];
    }

    /** Sets a term's language and, with $source_id, links it as that term's translation. */
    public static function set_term_language(int $term_id, string $code, int $source_id = 0): bool|WP_Error
    {
        if (!in_array($code, array_column(self::all(), 'code'), true)) {
            return new WP_Error('invalid_language', sprintf('Unknown language "%s".', $code), ['status' => 400]);
        }
        if (self::provider() === 'polylang') {
            pll_set_term_language($term_id, $code);
            if ($source_id > 0) {
                $group = self::term_translations($source_id);
                $group[$code] = $term_id;
                pll_save_term_translations($group);
            }
            return true;
        }
        if (self::provider() === 'wpml') {
            $term = get_term($term_id);
            if (!$term instanceof \WP_Term) {
                return new WP_Error('not_found', 'No term with that id.', ['status' => 404]);
            }
            $type = 'tax_' . $term->taxonomy;
            $source = $source_id > 0 ? get_term($source_id) : null;
            $details = $source instanceof \WP_Term ? apply_filters('wpml_element_language_details', null, ['element_id' => $source->term_taxonomy_id, 'element_type' => $type]) : null;
            do_action('wpml_set_element_language_details', [
                'element_id' => $term->term_taxonomy_id,
                'element_type' => $type,
                'trid' => $details->trid ?? false,
                'language_code' => $code,
                'source_language_code' => $details->language_code ?? null,
            ]);
            return true;
        }
        return new WP_Error('no_languages', 'This site has no multilingual plugin (Polylang or WPML).', ['status' => 400]);
    }

    /** The translation of a post or attachment in a language, if there is one. */
    public static function post_in(int $post_id, string $code): ?int
    {
        $id = self::translations($post_id)[$code] ?? null;
        return $id ? (int) $id : null;
    }

    /** How many items each language has (Polylang counts them; WPML does not say). @return array<string,int> */
    public static function counts(): array
    {
        if (self::provider() !== 'polylang') {
            return [];
        }
        $out = [];
        foreach ((array) pll_languages_list(['fields' => '']) as $lang) {
            $out[(string) $lang->slug] = (int) (method_exists($lang, 'get_tax_prop') ? $lang->get_tax_prop('language', 'count') : $lang->count);
        }
        return $out;
    }

    private static function wpml_post_language(int $post_id): ?string
    {
        $details = apply_filters('wpml_post_language_details', null, $post_id);
        return is_array($details) && !empty($details['language_code']) ? (string) $details['language_code'] : null;
    }
}

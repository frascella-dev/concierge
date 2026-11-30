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

    private static function wpml_post_language(int $post_id): ?string
    {
        $details = apply_filters('wpml_post_language_details', null, $post_id);
        return is_array($details) && !empty($details['language_code']) ? (string) $details['language_code'] : null;
    }
}

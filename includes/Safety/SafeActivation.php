<?php

/**
 * Activating a plugin or a theme without taking the site down.
 *
 * Before: WordPress's own checks (requirements, a sandboxed load of the plugin file).
 * After: the site is asked for its home page and its REST API, as a visitor would; a 500 or
 * WordPress's "critical error" page means the change broke it, and it is undone at once.
 * Where the site cannot call itself (some hosts block it), the change stays and the answer
 * says it could not be verified.
 */

declare(strict_types=1);

namespace Concierge\Safety;

use WP_Error;

final class SafeActivation
{
    /** @return array{healthy:bool|null,checked:list<string>,problem?:string} */
    public static function check(): array
    {
        $checked = [];
        foreach ([home_url('/'), rest_url()] as $url) {
            /** The address the site calls to check itself (for containers and proxies). */
            $url = (string) apply_filters('concierge_loopback_url', add_query_arg('concierge_health', (string) time(), $url));
            $response = wp_remote_get($url, [
                'timeout' => 20,
                // A redirect (to https, to the canonical host) means PHP ran: that is enough.
                'redirection' => 0,
                'sslverify' => (bool) apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, as Site Health uses it
                'headers' => ['Cache-Control' => 'no-cache'],
            ]);
            $checked[] = $url;
            if (is_wp_error($response)) {
                return ['healthy' => null, 'checked' => $checked, 'problem' => 'The site could not call itself to check: ' . $response->get_error_message()];
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            $body = (string) wp_remote_retrieve_body($response);
            if ($code >= 500 || str_contains($body, 'There has been a critical error') || preg_match('/<b>(Fatal|Parse) error<\/b>/', $body)) {
                $snippet = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($body)));
                return ['healthy' => false, 'checked' => $checked, 'problem' => sprintf('%s answered HTTP %d: %s', $url, $code, mb_substr($snippet, 0, 300))];
            }
        }
        return ['healthy' => true, 'checked' => $checked];
    }

    /** @return array<string,mixed>|WP_Error */
    public static function activate_plugin(string $file): array|WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $valid = validate_plugin($file);
        if (is_wp_error($valid)) {
            return $valid;
        }
        if (is_plugin_active($file)) {
            return ['plugin' => $file, 'active' => true, 'already' => true];
        }
        $requirements = validate_plugin_requirements($file);
        if (is_wp_error($requirements)) {
            return $requirements;
        }
        $level = ob_get_level();
        try {
            // Loads the plugin once in this request: a parse error or exception is caught here.
            ob_start();
            plugin_sandbox_scrape($file);
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            return new WP_Error('plugin_broken', 'The plugin fails to load: ' . $e->getMessage(), ['status' => 409]);
        }
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        $result = activate_plugin($file, '', false, false);
        if (is_wp_error($result)) {
            return $result;
        }
        $health = self::check();
        if ($health['healthy'] === false) {
            deactivate_plugins($file, true);
            return new WP_Error('rolled_back', 'Activating it broke the site, so it was deactivated again. ' . ($health['problem'] ?? ''), ['status' => 409]);
        }
        return array_filter(['plugin' => $file, 'active' => true, 'verified' => $health['healthy'] === true, 'warning' => $health['problem'] ?? null]);
    }

    /** @return array<string,mixed>|WP_Error */
    public static function switch_theme(string $stylesheet): array|WP_Error
    {
        $theme = wp_get_theme($stylesheet);
        if (!$theme->exists()) {
            return new WP_Error('not_found', 'No installed theme with that name.', ['status' => 404]);
        }
        if (!$theme->is_allowed()) {
            return new WP_Error('forbidden', 'That theme is not allowed on this site.', ['status' => 403]);
        }
        $errors = $theme->errors();
        if (is_wp_error($errors) && $errors->has_errors()) {
            return $errors;
        }
        $previous = get_stylesheet();
        switch_theme($stylesheet);
        $health = self::check();
        if ($health['healthy'] === false) {
            switch_theme($previous);
            return new WP_Error('rolled_back', 'Switching theme broke the site, so the previous theme is back. ' . ($health['problem'] ?? ''), ['status' => 409]);
        }
        return array_filter(['theme' => $stylesheet, 'previous' => $previous, 'verified' => $health['healthy'] === true, 'warning' => $health['problem'] ?? null]);
    }
}

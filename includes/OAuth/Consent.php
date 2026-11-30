<?php

/**
 * The consent screen: who wants to connect, where it sends you back, what it may do, for
 * how long. A self-contained page (no theme, no scripts from elsewhere) that cannot be
 * framed by another site.
 */

declare(strict_types=1);

namespace Concierge\OAuth;

use Concierge\Policy\Scopes;

final class Consent
{
    /** @return array<string,array{label:string,seconds:int}> */
    public static function lifetimes(): array
    {
        return [
            '30d' => ['label' => __('30 days', 'concierge'), 'seconds' => 30 * DAY_IN_SECONDS],
            '90d' => ['label' => __('90 days', 'concierge'), 'seconds' => 90 * DAY_IN_SECONDS],
            '1y' => ['label' => __('1 year', 'concierge'), 'seconds' => YEAR_IN_SECONDS],
            'never' => ['label' => __('Until I disconnect it', 'concierge'), 'seconds' => 0],
        ];
    }

    /**
     * Scopes the person may grant: what was asked, minus what their role could never use.
     *
     * @param list<string> $requested
     * @return list<string>
     */
    public static function grantable(array $requested, int $user_id): array
    {
        $user = get_userdata($user_id);
        $out = [];
        foreach ($requested as $scope) {
            if (self::role_can($scope, $user)) {
                $out[] = $scope;
            }
        }
        return $out;
    }

    /** Whether a scope means anything on this site (shop scopes need WooCommerce). */
    public static function applies(string $scope): bool
    {
        return !str_starts_with($scope, 'woocommerce:') || class_exists('WooCommerce');
    }

    private static function role_can(string $scope, \WP_User|false $user): bool
    {
        if (!$user) {
            return false;
        }
        $needs = [
            'content:read' => 'read',
            'content:write' => 'edit_posts',
            'media:write' => 'upload_files',
            'comments:moderate' => 'moderate_comments',
            'users:manage' => 'list_users',
            'site:manage' => 'edit_theme_options',
            'extensions:manage' => 'activate_plugins',
            'woocommerce:read' => class_exists('WooCommerce') ? 'edit_products' : 'do_not_allow',
            'woocommerce:write' => class_exists('WooCommerce') ? 'manage_woocommerce' : 'do_not_allow',
            'woocommerce:customers' => class_exists('WooCommerce') ? 'manage_woocommerce' : 'do_not_allow',
            'abilities:run' => 'read',
            'developer' => 'manage_options',
        ];
        $cap = $needs[$scope] ?? 'read';
        return $cap !== 'do_not_allow' && user_can($user, $cap);
    }

    /**
     * @param array<string,string> $params
     * @param array<string,mixed>  $client
     * @param list<string>         $requested
     */
    public static function render(array $params, array $client, int $user_id, array $requested, string $action): void
    {
        $identity = Clients::identity($client, $params['redirect_uri']);
        $user = get_userdata($user_id);
        $all = Scopes::all();
        // Permissions for plugins this site does not run are not worth a line.
        $requested = array_values(array_filter($requested, [self::class, 'applies']));
        $grantable = self::grantable($requested, $user_id);
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $icon = get_site_icon_url(128);
        $nonce = wp_create_nonce('concierge_authorize_' . $params['client_id']);
        $lifetimes = self::lifetimes();
        $logout = wp_logout_url(add_query_arg([], $action));

        self::headers();
        include CONCIERGE_DIR . 'templates/consent.php';
    }

    public static function error_page(string $title, string $message, bool $signed_in): void
    {
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $icon = get_site_icon_url(128);
        self::headers(400);
        include CONCIERGE_DIR . 'templates/consent-error.php';
    }

    private static function headers(int $status = 200): void
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
    }
}

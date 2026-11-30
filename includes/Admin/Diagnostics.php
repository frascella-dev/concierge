<?php

/**
 * Can AI clients reach this site? The checks behind "Concierge → Connect" and Site Health.
 *
 * Each check calls the site the way a client would (from the server itself, so it cannot
 * prove the internet reaches it, but it catches what usually breaks: HTTP instead of HTTPS,
 * an Authorization header dropped by the server, /.well-known swallowed by the host, a
 * security plugin closing the REST API, a cache in front of the endpoint).
 */

declare(strict_types=1);

namespace Concierge\Admin;

use Concierge\Mcp\Endpoint;

final class Diagnostics
{
    public static function boot(): void
    {
        add_action('rest_api_init', static function (): void {
            // Answers whether the Authorization header arrived; never what it held.
            register_rest_route('concierge/v1', '/diagnostics/authorization', [
                'methods' => 'GET',
                'callback' => static fn () => ['received' => \Concierge\Auth\Authenticator::authorization_header() === 'Bearer concierge-diagnostics'],
                'permission_callback' => '__return_true',
            ]);
            self::register_health_route();
        });
        add_filter('site_status_tests', [self::class, 'site_health']);
    }

    /** @return list<array{id:string,label:string,status:string,detail:string,fix?:string}> */
    public static function run(): array
    {
        $checks = [];

        $https = str_starts_with(home_url(), 'https://');
        $checks[] = [
            'id' => 'https',
            'label' => __('HTTPS', 'concierge'),
            'status' => $https ? 'good' : (in_array(wp_get_environment_type(), ['local', 'development'], true) ? 'recommended' : 'critical'),
            'detail' => $https ? __('The site is served over HTTPS.', 'concierge') : __('Claude.ai and ChatGPT only connect to HTTPS sites. Local tools (Claude Code, Cursor) work without it.', 'concierge'),
        ];

        $well_known = self::get(home_url('/.well-known/oauth-authorization-server'));
        $ok = $well_known['code'] === 200 && str_contains($well_known['body'], '"issuer"');
        $checks[] = [
            'id' => 'well_known',
            'label' => __('Discovery documents', 'concierge'),
            'status' => $ok ? 'good' : 'recommended',
            'detail' => $ok
                ? __('/.well-known/oauth-authorization-server answers.', 'concierge')
                : __('/.well-known/ does not reach WordPress (the host may intercept it). Clients still find the documents through the 401 response, but some strict ones may not.', 'concierge'),
            'fix' => $ok ? null : __('Ask your host to let /.well-known/oauth-* through to WordPress, or add a rewrite to index.php.', 'concierge'),
        ];

        $metadata = self::get(rest_url('concierge/v1/oauth/metadata'));
        $ok = $metadata['code'] === 200;
        $checks[] = [
            'id' => 'rest',
            'label' => __('REST API open to clients', 'concierge'),
            'status' => $ok ? 'good' : 'critical',
            'detail' => $ok ? __('The REST API answers without a login, as clients need.', 'concierge') : sprintf(
                /* translators: %d: HTTP status */
                __('The REST API answered HTTP %d without a login. A security plugin or firewall may block it.', 'concierge'),
                $metadata['code']
            ),
            'fix' => $ok ? null : __('Allow /wp-json/concierge/v1/ in your security plugin or firewall.', 'concierge'),
        ];

        $auth = self::get(rest_url('concierge/v1/diagnostics/authorization'), ['Authorization' => 'Bearer concierge-diagnostics']);
        $received = $auth['code'] === 200 && str_contains($auth['body'], '"received":true');
        $checks[] = [
            'id' => 'authorization',
            'label' => __('Authorization header', 'concierge'),
            'status' => $received ? 'good' : ($auth['code'] === 200 ? 'critical' : 'recommended'),
            'detail' => $received ? __('The server passes the Authorization header to WordPress.', 'concierge') : __('The server drops the Authorization header, so tokens never reach WordPress.', 'concierge'),
            'fix' => $received ? null : 'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1',
        ];

        $mcp = self::post(Endpoint::url());
        $ok = $mcp['code'] === 401 && str_contains(strtolower((string) ($mcp['headers']['www-authenticate'] ?? '')), 'resource_metadata');
        $cached = (string) ($mcp['headers']['x-cache'] ?? $mcp['headers']['cf-cache-status'] ?? '');
        $checks[] = [
            'id' => 'endpoint',
            'label' => __('MCP endpoint', 'concierge'),
            'status' => $ok ? (stripos($cached, 'hit') !== false ? 'recommended' : 'good') : 'critical',
            'detail' => $ok
                ? (stripos($cached, 'hit') !== false ? __('It answers, but a cache reports a hit: exclude /wp-json/concierge/ from caching.', 'concierge') : __('It answers and asks clients to sign in.', 'concierge'))
                : sprintf(/* translators: %d: HTTP status */ __('It answered HTTP %d instead of 401.', 'concierge'), $mcp['code']),
        ];

        $checks[] = [
            'id' => 'object_cache',
            'label' => __('Persistent object cache', 'concierge'),
            'status' => wp_using_ext_object_cache() ? 'good' : 'recommended',
            'detail' => wp_using_ext_object_cache() ? __('Rate limits are counted in the object cache.', 'concierge') : __('Without a persistent object cache, rate limits are counted in the database: it works, a little slower.', 'concierge'),
        ];

        return array_map(static fn ($c) => array_filter($c, static fn ($v) => $v !== null), $checks);
    }

    /**
     * @param array<string,string> $headers
     * @return array{code:int,body:string,headers:array<string,string>}
     */
    private static function get(string $url, array $headers = []): array
    {
        return self::request('GET', $url, $headers);
    }

    /** @return array{code:int,body:string,headers:array<string,string>} */
    private static function post(string $url): array
    {
        return self::request('POST', $url, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
    }

    /**
     * @param array<string,string> $headers
     * @return array{code:int,body:string,headers:array<string,string>}
     */
    private static function request(string $method, string $url, array $headers, string $body = ''): array
    {
        $url = (string) apply_filters('concierge_loopback_url', $url);
        $response = wp_remote_request($url, [
            'method' => $method,
            'headers' => $headers,
            'body' => $body,
            'timeout' => 10,
            'redirection' => 2,
            'sslverify' => (bool) apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter
        ]);
        if (is_wp_error($response)) {
            return ['code' => 0, 'body' => $response->get_error_message(), 'headers' => []];
        }
        $out = [];
        foreach (wp_remote_retrieve_headers($response) as $name => $value) {
            $out[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }
        return ['code' => (int) wp_remote_retrieve_response_code($response), 'body' => (string) wp_remote_retrieve_body($response), 'headers' => $out];
    }

    /**
     * Site Health runs the check asynchronously, through a REST route of ours.
     *
     * @param array<string,mixed> $tests
     * @return array<string,mixed>
     */
    public static function site_health(array $tests): array
    {
        $tests['async']['concierge'] = [
            'label' => __('AI clients can connect (Concierge)', 'concierge'),
            'test' => rest_url('concierge/v1/site-health'),
            'has_rest' => true,
            'async_direct_test' => [self::class, 'health_result'],
        ];
        return $tests;
    }

    public static function register_health_route(): void
    {
        register_rest_route('concierge/v1', '/site-health', [
            'methods' => 'GET',
            'callback' => static fn () => self::health_result(),
            'permission_callback' => static fn () => current_user_can('view_site_health_checks'),
        ]);
    }

    /** @return array<string,mixed> */
    public static function health_result(): array
    {
        $problems = array_filter(self::run(), static fn ($c) => $c['status'] !== 'good' && $c['id'] !== 'object_cache');
        $critical = array_filter($problems, static fn ($c) => $c['status'] === 'critical');
        $description = '<p>' . esc_html__('Concierge checked whether Claude, ChatGPT and other MCP clients can sign in and call this site.', 'concierge') . '</p>';
        if ($problems !== []) {
            $description .= '<ul>';
            foreach ($problems as $problem) {
                $description .= '<li><strong>' . esc_html($problem['label']) . ':</strong> ' . esc_html($problem['detail']) . (isset($problem['fix']) ? ' <code>' . esc_html($problem['fix']) . '</code>' : '') . '</li>';
            }
            $description .= '</ul>';
        }
        return [
            'label' => $problems === [] ? __('AI clients can connect', 'concierge') : __('AI clients may not be able to connect', 'concierge'),
            'status' => $critical !== [] ? 'critical' : ($problems !== [] ? 'recommended' : 'good'),
            'badge' => ['label' => 'Concierge', 'color' => 'blue'],
            'description' => $description,
            'actions' => '<a href="' . esc_url(admin_url('admin.php?page=concierge')) . '">' . esc_html__('Open Concierge', 'concierge') . '</a>',
            'test' => 'concierge',
        ];
    }
}

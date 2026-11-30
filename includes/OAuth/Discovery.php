<?php

/**
 * OAuth discovery: the documents that tell a client how to sign in.
 *
 * - Protected Resource Metadata (RFC 9728): which authorization server guards the MCP
 *   endpoint. Its URL travels in the WWW-Authenticate header of every 401, and it is also
 *   served at /.well-known/oauth-protected-resource/<endpoint path>.
 * - Authorization Server Metadata (RFC 8414): endpoints and capabilities, at
 *   /.well-known/oauth-authorization-server (and the OpenID-style paths clients also try).
 *
 * The well-known paths are answered on `init` from the request path, so they work without
 * rewrite rules; the REST copies work even where /.well-known never reaches WordPress.
 */

declare(strict_types=1);

namespace Concierge\OAuth;

use Concierge\Mcp\Endpoint;
use Concierge\Policy\Scopes;
use Concierge\Settings;
use WP_REST_Response;

final class Discovery
{
    public static function boot(): void
    {
        add_action('init', [self::class, 'serve_well_known'], 1);
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    /** The issuer: the site's address, without a trailing slash. */
    public static function issuer(): string
    {
        return untrailingslashit(home_url());
    }

    public static function resource_metadata_url(): string
    {
        return rest_url('concierge/v1/oauth/protected-resource');
    }

    /** @return list<string> what the challenge asks for: a site manager, minus developer and PII scopes */
    public static function default_scopes(): array
    {
        return Scopes::presets()['manager']['scopes'];
    }

    /** @return array<string,mixed> */
    public static function protected_resource(): array
    {
        return [
            'resource' => Endpoint::url(),
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => array_keys(Scopes::all()),
            'bearer_methods_supported' => ['header'],
            'resource_name' => sprintf('Concierge — %s', wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)),
            'resource_documentation' => 'https://github.com/frascella-dev/concierge#readme',
        ];
    }

    /** @return array<string,mixed> */
    public static function authorization_server(): array
    {
        $methods = ['none', 'client_secret_post', 'client_secret_basic'];
        $meta = [
            'issuer' => self::issuer(),
            'authorization_endpoint' => rest_url('concierge/v1/oauth/authorize'),
            'token_endpoint' => rest_url('concierge/v1/oauth/token'),
            'revocation_endpoint' => rest_url('concierge/v1/oauth/revoke'),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => $methods,
            'revocation_endpoint_auth_methods_supported' => $methods,
            'scopes_supported' => array_keys(Scopes::all()),
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => (bool) Settings::get('cimd'),
            'service_documentation' => 'https://github.com/frascella-dev/concierge/blob/main/docs/connecting.md',
        ];
        if (Settings::get('dcr')) {
            $meta['registration_endpoint'] = rest_url('concierge/v1/oauth/register');
        }
        return $meta;
    }

    public static function register_routes(): void
    {
        register_rest_route('concierge/v1', '/oauth/protected-resource', [
            'methods' => 'GET',
            'callback' => static fn () => self::json(self::protected_resource()),
            'permission_callback' => '__return_true',
        ]);
        register_rest_route('concierge/v1', '/oauth/metadata', [
            'methods' => 'GET',
            'callback' => static fn () => self::json(self::authorization_server()),
            'permission_callback' => '__return_true',
        ]);
    }

    /** @param array<string,mixed> $data */
    private static function json(array $data): WP_REST_Response
    {
        $response = new WP_REST_Response($data, 200);
        $response->header('Access-Control-Allow-Origin', '*');
        $response->header('Cache-Control', 'public, max-age=3600');
        return $response;
    }

    /** Answers the /.well-known documents straight from the request path. */
    public static function serve_well_known(): void
    {
        $path = self::request_path();
        if ($path === null || !str_contains($path, '/.well-known/')) {
            return;
        }
        $document = self::document_for($path);
        if ($document === null) {
            return;
        }
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            self::cors();
            status_header(204);
            exit;
        }
        self::cors();
        status_header(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo wp_json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /** @return array<string,mixed>|null */
    public static function document_for(string $path): ?array
    {
        $home_path = untrailingslashit((string) wp_parse_url(home_url(), PHP_URL_PATH));
        $resource_path = (string) wp_parse_url(Endpoint::url(), PHP_URL_PATH);
        $path = untrailingslashit($path);

        $resource_docs = [
            '/.well-known/oauth-protected-resource' . $resource_path,
            '/.well-known/oauth-protected-resource' . $home_path,
            $home_path . '/.well-known/oauth-protected-resource',
        ];
        if (in_array($path, array_map('untrailingslashit', $resource_docs), true)) {
            return self::protected_resource();
        }

        $server_docs = [
            '/.well-known/oauth-authorization-server' . $home_path,
            '/.well-known/openid-configuration' . $home_path,
            $home_path . '/.well-known/oauth-authorization-server',
            $home_path . '/.well-known/openid-configuration',
        ];
        if (in_array($path, array_map('untrailingslashit', $server_docs), true)) {
            return self::authorization_server();
        }
        return null;
    }

    private static function request_path(): ?string
    {
        if (empty($_SERVER['REQUEST_URI'])) {
            return null;
        }
        $uri = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']));
        $path = wp_parse_url($uri, PHP_URL_PATH);
        return is_string($path) ? $path : null;
    }

    private static function cors(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, MCP-Protocol-Version, Authorization');
    }
}

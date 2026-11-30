<?php

/**
 * The MCP endpoint over Streamable HTTP: POST /wp-json/concierge/v1/mcp.
 *
 * It answers before the REST server parses anything (rest_pre_dispatch), so a malformed
 * body gets a JSON-RPC parse error rather than a WordPress one, and it prints its own
 * body (rest_pre_serve_request) so the JSON is exactly what the protocol expects.
 * Every response is a single application/json body; no streams, no sessions.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

use Concierge\Auth\Authenticator;
use Concierge\OAuth\Discovery;
use Concierge\Policy\Access;
use Concierge\Settings;
use WP_REST_Request;
use WP_REST_Response;

final class Endpoint
{
    public const NAMESPACE = 'concierge/v1';
    public const ROUTE = '/mcp';

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register']);
        add_filter('rest_pre_dispatch', [self::class, 'pre_dispatch'], 5, 3);
        add_filter('rest_pre_serve_request', [self::class, 'serve'], 5, 4);
        add_filter('rest_allowed_cors_headers', [self::class, 'cors_headers']);
        add_filter('rest_exposed_cors_headers', [self::class, 'exposed_headers']);
    }

    public static function url(): string
    {
        return rest_url(self::NAMESPACE . self::ROUTE);
    }

    public static function register(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            'methods' => ['GET', 'POST', 'DELETE'],
            // Never reached: pre_dispatch answers first. Registered so the route is listed and
            // OPTIONS preflights are answered by WordPress.
            'callback' => static fn () => new WP_REST_Response(null, 405),
            'permission_callback' => '__return_true',
        ]);
    }

    public static function pre_dispatch(mixed $result, \WP_REST_Server $server, WP_REST_Request $request): mixed
    {
        if ($request->get_route() !== '/' . self::NAMESPACE . self::ROUTE || $request->get_method() === 'OPTIONS') {
            return $result;
        }
        return self::handle($request);
    }

    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow'];

        if ($request->get_method() !== 'POST') {
            return self::respond(null, 405, $headers + ['Allow' => 'POST, OPTIONS']);
        }

        $origin = $request->get_header('origin');
        if ($origin !== null && !self::origin_allowed($origin)) {
            return self::respond(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => RpcError::INVALID_REQUEST, 'message' => 'Origin not allowed']], 403, $headers);
        }
        if (!Access::ip_allowed(Access::client_ip())) {
            return self::respond(['error' => 'forbidden', 'error_description' => 'This address is not allowed to connect.'], 403, $headers);
        }

        $body = $request->get_body();
        /** The largest MCP request body, in bytes (uploads in base64 need room). */
        $max = (int) apply_filters('concierge_max_request_bytes', 64 * MB_IN_BYTES);
        if (strlen($body) > $max) {
            return self::respond(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => RpcError::INVALID_REQUEST, 'message' => 'Request too large']], 413, $headers);
        }

        $connection = Authenticator::authenticate(self::url());
        if (is_wp_error($connection)) {
            $data = (array) $connection->get_error_data();
            $status = (int) ($data['status'] ?? 401);
            if ($status === 401) {
                $headers['WWW-Authenticate'] = self::challenge((string) ($data['challenge'] ?? ''), $connection->get_error_message());
            }
            return self::respond(['error' => $status === 401 ? 'invalid_token' : 'forbidden', 'error_description' => $connection->get_error_message()], $status, $headers);
        }

        $message = json_decode($body, true);
        if ($message === null && json_last_error() !== JSON_ERROR_NONE) {
            return self::respond(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => RpcError::PARSE_ERROR, 'message' => 'Parse error']], 400, $headers);
        }

        $server = new Server($connection, 'http', self::mcp_headers($request));
        [$response, $status] = $server->handle($message);
        return self::respond($response, $status, $headers);
    }

    /** The WWW-Authenticate challenge that starts OAuth discovery (RFC 9728). */
    public static function challenge(string $error = '', string $description = ''): string
    {
        $parts = ['resource_metadata="' . Discovery::resource_metadata_url() . '"'];
        if ($error !== '') {
            array_unshift($parts, 'error="' . $error . '"');
            if ($description !== '') {
                $parts[] = 'error_description="' . str_replace('"', "'", $description) . '"';
            }
        }
        $parts[] = 'scope="' . implode(' ', Discovery::default_scopes()) . '"';
        return 'Bearer ' . implode(', ', $parts);
    }

    /** @param array<string,string> $headers */
    private static function respond(mixed $data, int $status, array $headers): WP_REST_Response
    {
        $response = new WP_REST_Response($data, $status, $headers);
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->set_matched_route('/' . self::NAMESPACE . self::ROUTE);
        return $response;
    }

    /**
     * Prints the MCP response exactly (WordPress would turn an empty body into "null").
     *
     * @param bool $served
     */
    public static function serve(mixed $served, mixed $result, WP_REST_Request $request, \WP_REST_Server $server): bool
    {
        if ($served || $request->get_route() !== '/' . self::NAMESPACE . self::ROUTE || $request->get_method() === 'OPTIONS') {
            return (bool) $served;
        }
        $data = $result instanceof \WP_HTTP_Response ? $result->get_data() : null;
        if ($data !== null && $request->get_method() !== 'HEAD') {
            echo Json::encode($data); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON for a machine, not HTML
        }
        return true;
    }

    /** @return array<string,string> the MCP headers, names lower-cased */
    private static function mcp_headers(WP_REST_Request $request): array
    {
        $out = [];
        foreach (['mcp-protocol-version', 'mcp-method', 'mcp-name', 'mcp-session-id'] as $name) {
            $value = $request->get_header($name);
            if ($value !== null) {
                $out[$name] = trim($value);
            }
        }
        return $out;
    }

    /**
     * Browsers send Origin; MCP clients running server-side usually do not. A browser-based
     * client must be on this site's origin, a loopback address in development, or listed in
     * the settings (DNS-rebinding protection the protocol requires).
     */
    public static function origin_allowed(string $origin): bool
    {
        $origin = untrailingslashit(strtolower(trim($origin)));
        if ($origin === 'null' || $origin === '') {
            return false;
        }
        $site = wp_parse_url(home_url());
        $own = strtolower(($site['scheme'] ?? 'https') . '://' . ($site['host'] ?? '') . (isset($site['port']) ? ':' . $site['port'] : ''));
        if ($origin === $own) {
            return true;
        }
        $allowed = array_map('strtolower', (array) Settings::get('allowed_origins'));
        $allowed = array_merge($allowed, ['https://claude.ai', 'https://claude.com', 'https://chatgpt.com', 'https://chat.openai.com']);
        if (in_array($origin, $allowed, true)) {
            return true;
        }
        if (in_array(wp_get_environment_type(), ['local', 'development'], true)) {
            $host = (string) wp_parse_url($origin, PHP_URL_HOST);
            return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        }
        /** Whether a browser Origin may call the MCP endpoint. */
        return (bool) apply_filters('concierge_origin_allowed', false, $origin);
    }

    /** @param list<string> $headers */
    public static function cors_headers(array $headers): array
    {
        return array_values(array_unique(array_merge($headers, ['Authorization', 'Content-Type', 'Accept', 'MCP-Protocol-Version', 'Mcp-Method', 'Mcp-Name', 'Mcp-Session-Id', 'Last-Event-ID'])));
    }

    /** @param list<string> $headers */
    public static function exposed_headers(array $headers): array
    {
        return array_values(array_unique(array_merge($headers, ['WWW-Authenticate', 'MCP-Protocol-Version'])));
    }
}

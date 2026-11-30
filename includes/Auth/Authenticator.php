<?php

/**
 * Who is calling the MCP endpoint.
 *
 * A Bearer token (OAuth access token or personal token) names a connection with scopes;
 * an Application Password (WordPress core, Basic auth) names a user and no scopes. Cookies
 * are not accepted: the endpoint is for clients, not browsers.
 */

declare(strict_types=1);

namespace Concierge\Auth;

use Concierge\Connection;
use Concierge\Policy\Access;
use WP_Error;

final class Authenticator
{
    /**
     * @return Connection|WP_Error a WP_Error carries 'status' 401 or 403, and 'challenge' for 401
     */
    public static function authenticate(string $resource): Connection|WP_Error
    {
        $header = self::authorization_header();

        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            if (!class_exists(\Concierge\OAuth\Tokens::class)) {
                return self::unauthorized('invalid_token', 'Bearer tokens are not supported by this version.');
            }
            $grant = \Concierge\OAuth\Tokens::authenticate($m[1], $resource);
            if (is_wp_error($grant)) {
                return self::unauthorized('invalid_token', $grant->get_error_message());
            }
            wp_set_current_user((int) $grant['user_id']);
            if (!Access::user_can_connect((int) $grant['user_id'])) {
                return new WP_Error('forbidden', 'This WordPress account is not allowed to use AI connections on this site.', ['status' => 403]);
            }
            return new Connection(
                user_id: (int) $grant['user_id'],
                channel: 'mcp',
                scopes: $grant['scopes'],
                grant_id: (int) $grant['id'],
                client: (string) $grant['client_name'],
                client_id: (string) $grant['client_id'],
                auth: $grant['type'] === 'pat' ? 'personal token' : 'oauth',
            );
        }

        // Application Passwords: WordPress core authenticated the request before we run.
        $user_id = get_current_user_id();
        if ($user_id > 0 && self::via_application_password()) {
            if (!Access::user_can_connect($user_id)) {
                return new WP_Error('forbidden', 'This WordPress account is not allowed to use AI connections on this site.', ['status' => 403]);
            }
            $name = (string) ($GLOBALS['wp_rest_application_password_uuid'] ?? '');
            $client = 'Application Password';
            if ($name !== '' && class_exists('WP_Application_Passwords')) {
                $item = \WP_Application_Passwords::get_user_application_password($user_id, $name);
                if (is_array($item) && !empty($item['name'])) {
                    $client = (string) $item['name'];
                }
            }
            return new Connection(user_id: $user_id, channel: 'mcp', scopes: null, client: $client, auth: 'application password');
        }

        if (str_starts_with(strtolower($header), 'basic ')) {
            return self::unauthorized('invalid_token', 'The Application Password was not accepted. Check the username and the password, and that Application Passwords are enabled.');
        }
        return self::unauthorized('', 'Sign in to connect to this site.');
    }

    private static function via_application_password(): bool
    {
        return !empty($GLOBALS['wp_rest_application_password_uuid']);
    }

    private static function unauthorized(string $error, string $description): WP_Error
    {
        return new WP_Error($error ?: 'unauthorized', $description, ['status' => 401, 'challenge' => $error]);
    }

    public static function authorization_header(): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($_SERVER[$key])) {
                return trim(sanitize_text_field(wp_unslash($_SERVER[$key])));
            }
        }
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    return trim(sanitize_text_field((string) $value));
                }
            }
        }
        return '';
    }
}

<?php

/**
 * The OAuth 2.1 authorization server: authorize (sign-in and consent), token, register,
 * revoke. What Claude, ChatGPT and other MCP clients use to connect with a URL and a click.
 *
 * - Authorization code with PKCE (S256 only), no implicit flow, no passwords.
 * - Redirect URIs match exactly; loopback ones on any port (native apps, Claude Code).
 * - Tokens are bound to the MCP endpoint (resource indicators, RFC 8707) and to the connection.
 * - The authorization response carries `iss` (RFC 9207).
 * - Errors before the redirect URI is trusted are shown on the page, never redirected.
 */

declare(strict_types=1);

namespace Concierge\OAuth;

use Concierge\Install\Installer;
use Concierge\Mcp\Endpoint;
use Concierge\Policy\Access;
use Concierge\Policy\Scopes;
use Concierge\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Server
{
    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_routes(): void
    {
        $public = ['permission_callback' => '__return_true'];
        register_rest_route('concierge/v1', '/oauth/authorize', ['methods' => ['GET', 'POST'], 'callback' => [self::class, 'authorize']] + $public);
        register_rest_route('concierge/v1', '/oauth/token', ['methods' => 'POST', 'callback' => [self::class, 'token']] + $public);
        register_rest_route('concierge/v1', '/oauth/register', ['methods' => 'POST', 'callback' => [self::class, 'register']] + $public);
        register_rest_route('concierge/v1', '/oauth/revoke', ['methods' => 'POST', 'callback' => [self::class, 'revoke']] + $public);
    }

    /* ---------------------------------------------------------------- authorize */

    public static function authorize(WP_REST_Request $request): WP_REST_Response
    {
        $params = self::authorize_params($request);
        $client = Clients::resolve($params['client_id']);
        if (is_wp_error($client)) {
            self::page_error(__('This app cannot connect', 'concierge'), $client->get_error_message());
        }

        // The redirect URI must be the client's before anything is sent back to it.
        if ($params['redirect_uri'] === '' && count($client['redirect_uris']) === 1) {
            $params['redirect_uri'] = (string) $client['redirect_uris'][0];
        }
        if ($params['redirect_uri'] === '' || !Clients::redirect_matches($client, $params['redirect_uri'])) {
            self::page_error(__('This app cannot connect', 'concierge'), __('The address it wants to send you back to is not one it registered.', 'concierge'));
        }

        $fail = static fn (string $error, string $description) => self::redirect_error($params, $error, $description);
        if ($params['response_type'] !== 'code') {
            $fail('unsupported_response_type', 'Only response_type=code is supported.');
        }
        if ($params['code_challenge'] === '' || $params['code_challenge_method'] !== 'S256') {
            $fail('invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{43,128}$/', $params['code_challenge'])) {
            $fail('invalid_request', 'code_challenge is malformed.');
        }
        if ($params['resource'] !== '' && !Tokens::same_resource($params['resource'], Endpoint::url())) {
            $fail('invalid_target', 'This server only issues tokens for ' . Endpoint::url());
        }
        if (!Settings::get('enabled')) {
            $fail('temporarily_unavailable', 'AI access to this site is paused.');
        }

        // Signed in? Without a REST nonce WordPress ignores the cookie here, so read it directly.
        $user_id = (int) wp_validate_auth_cookie('', 'logged_in');
        if ($user_id === 0) {
            wp_safe_redirect(wp_login_url(self::self_url($params)));
            exit;
        }
        wp_set_current_user($user_id);
        if (!Access::user_can_connect($user_id)) {
            self::page_error(__('Your account cannot connect AI apps', 'concierge'), __('The site administrator has not allowed your role to use AI connections. Ask them, or sign in with another account.', 'concierge'), true);
        }

        $requested = Scopes::parse($params['scope']);
        if ($requested === []) {
            $requested = Discovery::default_scopes();
        }

        if ($request->get_method() === 'POST') {
            self::decide($request, $params, $client, $user_id, $requested);
        }

        Consent::render($params, $client, $user_id, $requested, self::self_url($params));
        exit;
    }

    /**
     * @param array<string,string> $params
     * @param array<string,mixed>  $client
     * @param list<string>         $requested
     */
    private static function decide(WP_REST_Request $request, array $params, array $client, int $user_id, array $requested): void
    {
        $nonce = (string) $request->get_param('_concierge_nonce');
        if (!wp_verify_nonce($nonce, 'concierge_authorize_' . $params['client_id'])) {
            self::page_error(__('This page expired', 'concierge'), __('Go back to your AI app and start connecting again.', 'concierge'), true);
        }
        if ($request->get_param('decision') !== 'allow') {
            self::redirect_error($params, 'access_denied', 'The person declined.');
        }
        $chosen = array_values(array_intersect(array_map('strval', (array) $request->get_param('scopes')), Consent::grantable($requested, $user_id)));
        if ($chosen === []) {
            self::redirect_error($params, 'invalid_scope', 'No permission was granted.');
        }
        $lifetimes = Consent::lifetimes();
        $lifetime = (string) $request->get_param('lifetime');
        $seconds = $lifetimes[$lifetime]['seconds'] ?? $lifetimes['90d']['seconds'];

        $identity = Clients::identity($client, $params['redirect_uri']);
        $grant_id = Grants::upsert($user_id, 'oauth', (string) $client['client_id'], $identity['name'], $chosen, Endpoint::url(), $seconds > 0 ? time() + $seconds : null);
        $code = Tokens::issue($grant_id, 'code', Tokens::CODE_TTL, [
            'client_id' => $client['client_id'],
            'redirect_uri' => $params['redirect_uri'],
            'code_challenge' => $params['code_challenge'],
            'resource' => Endpoint::url(),
        ]);
        global $wpdb;
        $wpdb->update(Installer::table('clients'), ['last_used_at' => current_time('mysql', true)], ['client_id' => $client['client_id']]);

        /** Fires when a person connects an AI client. */
        do_action('concierge_connected', $grant_id, $user_id, $client);
        self::redirect($params['redirect_uri'], ['code' => $code, 'state' => $params['state'], 'iss' => Discovery::issuer()]);
    }

    /** @return array<string,string> */
    private static function authorize_params(WP_REST_Request $request): array
    {
        $out = [];
        foreach (['response_type', 'client_id', 'redirect_uri', 'state', 'scope', 'code_challenge', 'code_challenge_method', 'resource'] as $key) {
            $value = $request->get_param($key);
            $out[$key] = is_string($value) ? trim(wp_unslash($value)) : '';
        }
        return $out;
    }

    /** @param array<string,string> $params */
    private static function self_url(array $params): string
    {
        return add_query_arg(array_map('rawurlencode', array_filter($params, static fn ($v) => $v !== '')), rest_url('concierge/v1/oauth/authorize'));
    }

    /** @param array<string,string> $params */
    private static function redirect_error(array $params, string $error, string $description): never
    {
        self::redirect($params['redirect_uri'], ['error' => $error, 'error_description' => $description, 'state' => $params['state'], 'iss' => Discovery::issuer()]);
    }

    /** @param array<string,string> $query */
    private static function redirect(string $uri, array $query): never
    {
        if (!Clients::acceptable_redirect($uri)) {
            self::page_error(__('This app cannot connect', 'concierge'), __('The address it wants to send you back to is not valid.', 'concierge'));
        }
        $query = array_filter($query, static fn ($v) => $v !== '');
        $separator = str_contains($uri, '?') ? '&' : '?';
        $location = $uri . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        nocache_headers();
        // Not wp_safe_redirect: the target is the client's own registered address, checked above.
        header('Location: ' . $location, true, 302);
        exit;
    }

    private static function page_error(string $title, string $message, bool $signed_in = false): never
    {
        Consent::error_page($title, $message, $signed_in);
        exit;
    }

    /* ---------------------------------------------------------------- token */

    public static function token(WP_REST_Request $request): WP_REST_Response
    {
        [$client_id, $secret] = self::client_credentials($request);
        $client = Clients::resolve($client_id);
        if (is_wp_error($client)) {
            return self::oauth_error('invalid_client', $client->get_error_message(), 401);
        }
        if (!Clients::authenticate($client, $secret)) {
            return self::oauth_error('invalid_client', 'Client authentication failed.', 401);
        }
        if (!Settings::get('enabled')) {
            return self::oauth_error('temporarily_unavailable', 'AI access to this site is paused by its owner.', 503);
        }
        return match ((string) $request->get_param('grant_type')) {
            'authorization_code' => self::exchange_code($request, $client),
            'refresh_token' => self::refresh($request, $client),
            default => self::oauth_error('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
        };
    }

    /** @param array<string,mixed> $client */
    private static function exchange_code(WP_REST_Request $request, array $client): WP_REST_Response
    {
        $code = (string) $request->get_param('code');
        $row = $code !== '' ? Tokens::find($code, 'code') : null;
        if (!$row) {
            return self::oauth_error('invalid_grant', 'The authorization code is invalid.');
        }
        if ($row['used_at'] !== null) {
            // A code presented twice was intercepted: end what it produced.
            Grants::revoke($row['grant_id']);
            return self::oauth_error('invalid_grant', 'The authorization code was already used.');
        }
        if (!Tokens::usable($row) || ($row['data']['client_id'] ?? '') !== $client['client_id']) {
            return self::oauth_error('invalid_grant', 'The authorization code is invalid or expired.');
        }
        $redirect = (string) $request->get_param('redirect_uri');
        // Required, as at authorization, unless the client has a single address (then implied).
        if ($redirect === '' && count((array) $client['redirect_uris']) !== 1) {
            return self::oauth_error('invalid_request', 'redirect_uri is required.');
        }
        if ($redirect !== '' && $redirect !== ($row['data']['redirect_uri'] ?? '')) {
            return self::oauth_error('invalid_grant', 'redirect_uri does not match the authorization request.');
        }
        $verifier = (string) $request->get_param('code_verifier');
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
            return self::oauth_error('invalid_grant', 'code_verifier is missing or malformed.');
        }
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!hash_equals((string) ($row['data']['code_challenge'] ?? ''), $challenge)) {
            return self::oauth_error('invalid_grant', 'PKCE verification failed.');
        }
        $resource = (string) $request->get_param('resource');
        if ($resource !== '' && !Tokens::same_resource($resource, (string) $row['data']['resource'])) {
            return self::oauth_error('invalid_target', 'resource does not match the authorization request.');
        }
        if (!Tokens::spend($row['id'])) {
            return self::oauth_error('invalid_grant', 'The authorization code was already used.');
        }
        $grant = Grants::active($row['grant_id']);
        if (!$grant) {
            return self::oauth_error('invalid_grant', 'The connection was revoked.');
        }
        return self::token_response(Tokens::pair($grant, (string) $client['client_id'], (string) $row['data']['resource']));
    }

    /** @param array<string,mixed> $client */
    private static function refresh(WP_REST_Request $request, array $client): WP_REST_Response
    {
        $token = (string) $request->get_param('refresh_token');
        $row = $token !== '' ? Tokens::find($token, 'refresh') : null;
        if (!$row || ($row['data']['client_id'] ?? '') !== $client['client_id']) {
            return self::oauth_error('invalid_grant', 'The refresh token is invalid.');
        }
        if ($row['revoked_at'] !== null) {
            // A replaced refresh token coming back means two parties hold this connection's
            // tokens (one of them stole them): end it.
            if (Grants::active($row['grant_id'])) {
                Grants::revoke($row['grant_id']);
            }
            return self::oauth_error('invalid_grant', 'The refresh token is no longer valid; the connection was ended for safety. Connect again.');
        }
        if ($row['expires_at'] !== null && strtotime($row['expires_at'] . ' UTC') <= time()) {
            return self::oauth_error('invalid_grant', 'The refresh token expired. Connect again.');
        }
        $grant = Grants::active($row['grant_id']);
        if (!$grant) {
            return self::oauth_error('invalid_grant', 'The connection was revoked or expired. Connect again.');
        }
        if ($row['used_at'] !== null || !Tokens::spend($row['id'])) {
            // Spent already. Within a minute it is a client retrying a lost response: replace
            // what that refresh produced. Later, the token leaked: end the connection.
            $spent = $row['used_at'] ? strtotime($row['used_at'] . ' UTC') : time();
            if (time() - $spent > MINUTE_IN_SECONDS) {
                Grants::revoke($row['grant_id']);
                return self::oauth_error('invalid_grant', 'The refresh token was already used; the connection was ended for safety. Connect again.');
            }
            self::revoke_successors($row);
        }

        $scope = (string) $request->get_param('scope');
        if ($scope !== '') {
            $narrower = Scopes::parse($scope);
            if (array_diff($narrower, $grant['scopes']) !== []) {
                return self::oauth_error('invalid_scope', 'A refresh cannot add permissions.');
            }
        }
        $pair = Tokens::pair($grant, (string) $client['client_id'], (string) ($row['data']['resource'] ?? Endpoint::url()));
        self::remember_successor($row, $pair);
        return self::token_response($pair);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $pair
     */
    private static function remember_successor(array $row, array $pair): void
    {
        global $wpdb;
        $data = $row['data'];
        $data['successors'] = [Tokens::hash((string) $pair['access_token']), Tokens::hash((string) $pair['refresh_token'])];
        $wpdb->update(Installer::table('tokens'), ['data' => wp_json_encode($data)], ['id' => $row['id']]);
    }

    /** @param array<string,mixed> $row */
    private static function revoke_successors(array $row): void
    {
        global $wpdb;
        $table = Installer::table('tokens');
        foreach ((array) ($row['data']['successors'] ?? []) as $hash) {
            $wpdb->update($table, ['revoked_at' => current_time('mysql', true)], ['token_hash' => (string) $hash]);
        }
    }

    /** @param array<string,mixed> $pair */
    private static function token_response(array $pair): WP_REST_Response
    {
        $response = new WP_REST_Response($pair, 200);
        $response->header('Cache-Control', 'no-store');
        $response->header('Pragma', 'no-cache');
        $response->header('Access-Control-Allow-Origin', '*');
        return $response;
    }

    /* ---------------------------------------------------------------- register */

    public static function register(WP_REST_Request $request): WP_REST_Response
    {
        if (!Settings::get('dcr')) {
            return self::oauth_error('access_denied', 'Dynamic client registration is disabled on this site.', 403);
        }
        // Registrations of clients Concierge cannot verify are limited per address. Known
        // clients (Claude, ChatGPT, apps on loopback) are not: all their users share the
        // vendor's few addresses.
        $key = 'concierge_dcr_' . md5(Access::client_ip());
        $count = (int) get_transient($key);
        /** Unverified client registrations allowed per hour from one address. */
        $limit = (int) apply_filters('concierge_dcr_hourly_limit', 20);
        if ($count >= $limit) {
            return self::oauth_error('slow_down', 'Too many registrations from this address. Try again later.', 429);
        }

        $allowed = Clients::new_client_allowed();
        if (is_wp_error($allowed)) {
            return self::oauth_error('slow_down', $allowed->get_error_message(), 429);
        }
        $meta = $request->get_json_params();
        if (!is_array($meta) || $meta === []) {
            $meta = $request->get_body_params();
        }
        $result = Clients::register(is_array($meta) ? $meta : []);
        if (is_wp_error($result)) {
            return self::oauth_error((string) $result->get_error_code(), $result->get_error_message());
        }
        $registered = Clients::get((string) $result['client_id']);
        if ($registered && !Clients::is_verified($registered)) {
            set_transient($key, $count + 1, HOUR_IN_SECONDS);
        }
        $response = new WP_REST_Response($result, 201);
        $response->header('Cache-Control', 'no-store');
        $response->header('Access-Control-Allow-Origin', '*');
        return $response;
    }

    /* ---------------------------------------------------------------- revoke */

    public static function revoke(WP_REST_Request $request): WP_REST_Response
    {
        [$client_id, $secret] = self::client_credentials($request);
        $client = $client_id !== '' ? Clients::resolve($client_id) : null;
        if (is_array($client) && !Clients::authenticate($client, $secret)) {
            return self::oauth_error('invalid_client', 'Client authentication failed.', 401);
        }
        $token = (string) $request->get_param('token');
        if ($token !== '') {
            Tokens::revoke($token);
        }
        // RFC 7009: unknown tokens are not an error.
        $response = new WP_REST_Response(null, 200);
        $response->header('Access-Control-Allow-Origin', '*');
        return $response;
    }

    /* ---------------------------------------------------------------- shared */

    /** @return array{0:string,1:?string} client_id and secret, from Basic auth or the body */
    private static function client_credentials(WP_REST_Request $request): array
    {
        $header = (string) $request->get_header('authorization');
        if (preg_match('/^Basic\s+(\S+)$/i', $header, $m)) {
            $decoded = base64_decode($m[1], true);
            if ($decoded !== false && str_contains($decoded, ':')) {
                [$id, $secret] = explode(':', $decoded, 2);
                return [rawurldecode($id), rawurldecode($secret)];
            }
        }
        $secret = $request->get_param('client_secret');
        return [(string) $request->get_param('client_id'), is_string($secret) ? $secret : null];
    }

    private static function oauth_error(string $error, string $description, int $status = 400): WP_REST_Response
    {
        $response = new WP_REST_Response(['error' => $error, 'error_description' => $description], $status);
        $response->header('Cache-Control', 'no-store');
        $response->header('Access-Control-Allow-Origin', '*');
        if ($status === 401) {
            $response->header('WWW-Authenticate', 'Basic realm="concierge"');
        }
        return $response;
    }
}

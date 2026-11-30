<?php

/**
 * Client ID Metadata Documents: the client_id is an https URL, and the JSON at that URL
 * describes the client (name, redirect URIs, logo).
 *
 * Fetching a URL a stranger chose is a server-side request: only public https hosts, no
 * redirects, a small size limit and a short timeout (clients wait at most ten seconds for
 * the authorization screen).
 */

declare(strict_types=1);

namespace Concierge\OAuth;

use WP_Error;

final class Cimd
{
    private const MAX_BYTES = 10240;

    /** @return array<string,mixed>|WP_Error the validated document, with _ttl in seconds */
    public static function fetch(string $url): array|WP_Error
    {
        if (!wp_http_validate_url($url) || !str_starts_with($url, 'https://')) {
            return new WP_Error('invalid_client', 'The client metadata URL must be a public https address.');
        }
        $response = wp_safe_remote_get($url, [
            'timeout' => 5,
            'redirection' => 0,
            'limit_response_size' => self::MAX_BYTES,
            'headers' => ['Accept' => 'application/json'],
            'user-agent' => 'Concierge/' . CONCIERGE_VERSION . ' (WordPress OAuth)',
        ]);
        if (is_wp_error($response)) {
            return new WP_Error('invalid_client', 'Could not read the client metadata: ' . $response->get_error_message());
        }
        if ((int) wp_remote_retrieve_response_code($response) !== 200) {
            return new WP_Error('invalid_client', sprintf('The client metadata URL answered HTTP %d.', (int) wp_remote_retrieve_response_code($response)));
        }
        $doc = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($doc)) {
            return new WP_Error('invalid_client', 'The client metadata is not JSON.');
        }
        $valid = self::validate($url, $doc);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $doc['_ttl'] = self::ttl((string) wp_remote_retrieve_header($response, 'cache-control'));
        return $doc;
    }

    /** @param array<string,mixed> $doc */
    public static function validate(string $url, array $doc): bool|WP_Error
    {
        if (($doc['client_id'] ?? null) !== $url) {
            return new WP_Error('invalid_client', 'The metadata document\'s client_id does not match its URL.');
        }
        if (!is_string($doc['client_name'] ?? null) || trim($doc['client_name']) === '') {
            return new WP_Error('invalid_client', 'The metadata document has no client_name.');
        }
        $uris = $doc['redirect_uris'] ?? null;
        if (!is_array($uris) || $uris === []) {
            return new WP_Error('invalid_client', 'The metadata document has no redirect_uris.');
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || !Clients::acceptable_redirect($uri)) {
                return new WP_Error('invalid_client', 'The metadata document lists a redirect URI that is not allowed.');
            }
        }
        $method = $doc['token_endpoint_auth_method'] ?? 'none';
        if ($method !== 'none') {
            return new WP_Error('invalid_client', 'Only public clients (token_endpoint_auth_method "none") may use a metadata document here.');
        }
        foreach (['client_secret', 'client_secret_expires_at'] as $forbidden) {
            if (array_key_exists($forbidden, $doc)) {
                return new WP_Error('invalid_client', 'A metadata document must not contain a client secret.');
            }
        }
        return true;
    }

    /** Seconds to keep a document: its Cache-Control max-age, between 5 minutes and a day. */
    private static function ttl(string $cache_control): int
    {
        if (preg_match('/max-age=(\d+)/', $cache_control, $m)) {
            return max(5 * MINUTE_IN_SECONDS, min(DAY_IN_SECONDS, (int) $m[1]));
        }
        return DAY_IN_SECONDS;
    }
}

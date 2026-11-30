<?php

/**
 * OAuth clients: registered by the client itself (Dynamic Client Registration, RFC 7591),
 * described by a metadata document at its client_id URL (Client ID Metadata Documents, the
 * MCP default), or created by hand.
 *
 * What a person can trust about a client is where it sends them back: the redirect URI. So
 * "verified" means every redirect goes to a host Concierge knows (Claude, ChatGPT) or to
 * this computer (a loopback address, as Claude Code uses).
 */

declare(strict_types=1);

namespace Concierge\OAuth;

use Concierge\Install\Installer;
use Concierge\Policy\Access;
use Concierge\Settings;
use WP_Error;

final class Clients
{
    /** Hosts whose clients are shown as verified, and who runs them. */
    public static function trusted_hosts(): array
    {
        /** Hosts of known MCP clients: host => vendor. */
        return apply_filters('concierge_trusted_clients', [
            'claude.ai' => 'Anthropic',
            'claude.com' => 'Anthropic',
            'anthropic.com' => 'Anthropic',
            'chatgpt.com' => 'OpenAI',
            'openai.com' => 'OpenAI',
            'chat.openai.com' => 'OpenAI',
        ]);
    }

    /**
     * The client behind a client_id: from the database, or fetched from its metadata URL.
     *
     * @return array<string,mixed>|WP_Error
     */
    public static function resolve(string $client_id): array|WP_Error
    {
        if ($client_id === '') {
            return new WP_Error('invalid_client', 'client_id is missing.');
        }
        $stored = self::get($client_id);
        if (self::is_metadata_url($client_id)) {
            if (!Settings::get('cimd')) {
                return new WP_Error('invalid_client', 'This site does not accept client metadata documents.');
            }
            $fresh = $stored && $stored['fetched_at'] && strtotime($stored['fetched_at'] . ' UTC') > time() - (int) ($stored['metadata']['_ttl'] ?? DAY_IN_SECONDS);
            if (!$stored) {
                $limited = self::new_client_allowed();
                if (is_wp_error($limited)) {
                    return $limited;
                }
            }
            if (!$fresh) {
                $fetched = Cimd::fetch($client_id);
                if (is_wp_error($fetched)) {
                    return $stored ?: $fetched;
                }
                $stored = self::save_cimd($client_id, $fetched);
            }
        }
        if (!$stored) {
            return new WP_Error('invalid_client', 'Unknown client. Register it first.');
        }
        if (Settings::get('trusted_clients_only') && !self::is_verified($stored)) {
            return new WP_Error('unauthorized_client', 'This site only accepts verified AI clients.');
        }
        return $stored;
    }

    /**
     * Unknown clients cost an outgoing request and a row each: at most 30 new ones an hour
     * from one address, and 1000 a day in all (filterable). Counts the attempt.
     */
    public static function new_client_allowed(): bool|WP_Error
    {
        global $wpdb;
        $key = 'concierge_new_clients_' . md5(\Concierge\Policy\Access::client_ip());
        $count = (int) get_transient($key);
        /** New, unknown clients one address may introduce per hour. */
        if ($count >= (int) apply_filters('concierge_new_clients_hourly_limit', 30)) {
            return new WP_Error('slow_down', 'Too many new clients from this address. Try again later.', ['status' => 429]);
        }
        $table = \Concierge\Install\Installer::table('clients');
        $today = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE created_at > %s", gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS))); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        /** New clients the site accepts per day, from everyone. */
        if ($today >= (int) apply_filters('concierge_new_clients_daily_limit', 1000)) {
            return new WP_Error('slow_down', 'This site is not accepting new clients right now. Try again tomorrow.', ['status' => 429]);
        }
        set_transient($key, $count + 1, HOUR_IN_SECONDS);
        return true;
    }

    public static function is_metadata_url(string $client_id): bool
    {
        $parts = wp_parse_url($client_id);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host']) && !empty($parts['path']) && $parts['path'] !== '/' && empty($parts['fragment']);
    }

    /** @return array<string,mixed>|null */
    public static function get(string $client_id): ?array
    {
        global $wpdb;
        $table = Installer::table('clients');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE client_id = %s", $client_id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ? self::decode($row) : null;
    }

    /**
     * Registers a client (RFC 7591). Returns the registration response.
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>|WP_Error
     */
    public static function register(array $meta): array|WP_Error
    {
        global $wpdb;
        $uris = $meta['redirect_uris'] ?? null;
        if (!is_array($uris) || $uris === []) {
            return new WP_Error('invalid_redirect_uri', 'redirect_uris is required.');
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || !self::acceptable_redirect($uri)) {
                return new WP_Error('invalid_redirect_uri', sprintf('Redirect URI not allowed: %s', is_string($uri) ? $uri : '(not a string)'));
            }
        }
        $method = (string) ($meta['token_endpoint_auth_method'] ?? 'none');
        if (!in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return new WP_Error('invalid_client_metadata', 'token_endpoint_auth_method must be none, client_secret_post or client_secret_basic.');
        }
        $grant_types = (array) ($meta['grant_types'] ?? ['authorization_code', 'refresh_token']);
        if (array_diff($grant_types, ['authorization_code', 'refresh_token']) !== []) {
            return new WP_Error('invalid_client_metadata', 'Only authorization_code and refresh_token grants are supported.');
        }

        $client_id = 'cnc_client_' . self::random(16);
        $secret = $method === 'none' ? null : 'cnc_secret_' . self::random(32);
        $name = mb_substr(sanitize_text_field((string) ($meta['client_name'] ?? '')), 0, 200);
        $stored_meta = array_filter([
            'client_uri' => self::https_url($meta['client_uri'] ?? null),
            'logo_uri' => self::https_url($meta['logo_uri'] ?? null),
            'token_endpoint_auth_method' => $method,
            'grant_types' => array_values($grant_types),
            'software_id' => isset($meta['software_id']) ? sanitize_text_field((string) $meta['software_id']) : null,
            'software_version' => isset($meta['software_version']) ? sanitize_text_field((string) $meta['software_version']) : null,
            'registered_ip' => Access::client_ip(),
        ], static fn ($v) => $v !== null && $v !== '');

        $wpdb->insert(Installer::table('clients'), [
            'client_id' => $client_id,
            'secret_hash' => $secret ? Tokens::hash($secret) : null,
            'name' => $name,
            'type' => 'dcr',
            'redirect_uris' => wp_json_encode(array_values($uris)),
            'metadata' => wp_json_encode($stored_meta),
            'created_at' => current_time('mysql', true),
        ]);

        $response = [
            'client_id' => $client_id,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => array_values($grant_types),
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
        ];
        if ($secret) {
            $response['client_secret'] = $secret;
            $response['client_secret_expires_at'] = 0;
        }
        return $response;
    }

    /**
     * @param array<string,mixed> $doc a validated client metadata document
     * @return array<string,mixed>
     */
    private static function save_cimd(string $client_id, array $doc): array
    {
        global $wpdb;
        $table = Installer::table('clients');
        $data = [
            'name' => mb_substr(sanitize_text_field((string) $doc['client_name']), 0, 200),
            'type' => 'cimd',
            'redirect_uris' => wp_json_encode(array_values($doc['redirect_uris'])),
            'metadata' => wp_json_encode(array_filter([
                'client_uri' => self::https_url($doc['client_uri'] ?? null),
                'logo_uri' => self::https_url($doc['logo_uri'] ?? null),
                'token_endpoint_auth_method' => 'none',
                '_ttl' => (int) ($doc['_ttl'] ?? DAY_IN_SECONDS),
            ])),
            'fetched_at' => current_time('mysql', true),
        ];
        if (self::get($client_id)) {
            $wpdb->update($table, $data, ['client_id' => $client_id]);
        } else {
            $wpdb->insert($table, $data + ['client_id' => $client_id, 'created_at' => current_time('mysql', true)]);
        }
        return (array) self::get($client_id);
    }

    /**
     * A URI parsed strictly: only forms that PHP and browsers read the same way. Backslashes,
     * whitespace, control characters, credentials ("user@host") and anything that does not
     * rebuild to the same string are refused, so a host cannot be faked
     * ("https://evil.example\@claude.ai/" is evil.example for a browser).
     *
     * @return array<string,mixed>|null
     */
    public static function strict_parts(string $uri): ?array
    {
        if ($uri === '' || strlen($uri) > 2000 || preg_match('/[\\\\\s\x00-\x1f\x7f]/', $uri)) {
            return null;
        }
        $parts = wp_parse_url($uri);
        if (!is_array($parts) || empty($parts['scheme']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        if (in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            $host = (string) ($parts['host'] ?? '');
            if (!preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9.-]*[a-z0-9])?)$/i', $host)) {
                return null;
            }
            $rebuilt = $parts['scheme'] . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            if ($rebuilt !== $uri) {
                return null;
            }
        } elseif (str_contains($uri, '@')) {
            return null;
        }
        return $parts;
    }

    /** Whether a redirect URI is one a client may register. */
    public static function acceptable_redirect(string $uri): bool
    {
        $parts = self::strict_parts($uri);
        if ($parts === null) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme === 'https') {
            return !empty($parts['host']);
        }
        if ($scheme === 'http') {
            return self::is_loopback((string) ($parts['host'] ?? ''));
        }
        // Private-use schemes of native apps (cursor://, vscode://…), never script-capable ones.
        return (bool) preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) && !in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'blob', 'about', 'ftp', 'ws', 'wss'], true);
    }

    /**
     * Whether a redirect URI sent in a request is one of the client's. Loopback addresses
     * match on any port (RFC 8252 §7.3), as native clients pick a free one each time.
     *
     * @param array<string,mixed> $client
     */
    public static function redirect_matches(array $client, string $uri): bool
    {
        if (!self::acceptable_redirect($uri)) {
            return false;
        }
        foreach ((array) $client['redirect_uris'] as $registered) {
            if (!self::acceptable_redirect((string) $registered)) {
                continue;
            }
            if ($registered === $uri) {
                return true;
            }
            $a = wp_parse_url((string) $registered);
            $b = wp_parse_url($uri);
            if (is_array($a) && is_array($b) && ($a['scheme'] ?? '') === 'http' && ($b['scheme'] ?? '') === 'http'
                && self::is_loopback((string) ($a['host'] ?? '')) && ($a['host'] ?? '') === ($b['host'] ?? '')
                && ($a['path'] ?? '/') === ($b['path'] ?? '/') && ($a['query'] ?? '') === ($b['query'] ?? '')) {
                return true;
            }
        }
        return false;
    }

    public static function is_loopback(string $host): bool
    {
        return in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * Who the client is, as the consent screen tells it.
     *
     * @param array<string,mixed> $client
     * @return array{name:string,verified:bool,vendor:string,hosts:list<string>,local:bool,logo:string}
     */
    public static function identity(array $client, string $redirect_uri = ''): array
    {
        $trusted = self::trusted_hosts();
        $uris = $redirect_uri !== '' ? [$redirect_uri] : (array) $client['redirect_uris'];
        $hosts = [];
        $verified = true;
        $local = false;
        $vendor = '';
        foreach ($uris as $uri) {
            $parts = self::strict_parts((string) $uri);
            if ($parts === null) {
                $verified = false;
                $hosts[] = __('an address that cannot be checked', 'concierge');
                continue;
            }
            $host = strtolower((string) ($parts['host'] ?? ''));
            $scheme = strtolower((string) $parts['scheme']);
            if ($scheme === 'http' && self::is_loopback($host)) {
                $local = true;
                $hosts[] = __('an app on this computer', 'concierge');
                continue;
            }
            $hosts[] = $host !== '' ? $host : $scheme . '://';
            // Only https to a trusted host is verified: a custom scheme can be claimed by any app.
            $match = $scheme === 'https' ? self::trusted_vendor($host, $trusted) : null;
            if ($match === null) {
                $verified = false;
            } else {
                $vendor = $match;
            }
        }
        if ($client['type'] === 'cimd') {
            $id_vendor = self::trusted_vendor(strtolower((string) wp_parse_url((string) $client['client_id'], PHP_URL_HOST)), $trusted);
            $verified = $verified && $id_vendor !== null;
            $vendor = $id_vendor ?? $vendor;
        }
        $name = (string) ($client['name'] ?: __('An unnamed app', 'concierge'));
        return [
            'name' => $name,
            'verified' => $verified && ($vendor !== '' || $local),
            'vendor' => $vendor,
            'hosts' => array_values(array_unique($hosts)),
            'local' => $local,
            'logo' => (string) ($client['metadata']['logo_uri'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $client */
    public static function is_verified(array $client): bool
    {
        return self::identity($client)['verified'];
    }

    /** @param array<string,string> $trusted */
    private static function trusted_vendor(string $host, array $trusted): ?string
    {
        foreach ($trusted as $domain => $vendor) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return $vendor;
            }
        }
        return null;
    }

    /** Checks a confidential client's secret; public clients pass with none. */
    public static function authenticate(array $client, ?string $secret): bool
    {
        if (empty($client['secret_hash'])) {
            return true;
        }
        return $secret !== null && hash_equals((string) $client['secret_hash'], Tokens::hash($secret));
    }

    /** Daily: forgets registered clients nobody connected with in 30 days. */
    public static function prune(): void
    {
        global $wpdb;
        $clients = Installer::table('clients');
        $grants = Installer::table('grants');
        $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query($wpdb->prepare("DELETE c FROM {$clients} c LEFT JOIN {$grants} g ON g.client_id = c.client_id AND g.revoked_at IS NULL WHERE c.type IN ('dcr','cimd') AND c.created_at < %s AND g.id IS NULL", $cutoff));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function decode(array $row): array
    {
        $row['redirect_uris'] = json_decode((string) $row['redirect_uris'], true) ?: [];
        $row['metadata'] = $row['metadata'] ? (json_decode((string) $row['metadata'], true) ?: []) : [];
        return $row;
    }

    private static function https_url(mixed $value): ?string
    {
        if (!is_string($value) || !str_starts_with($value, 'https://')) {
            return null;
        }
        return esc_url_raw($value) ?: null;
    }

    public static function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}

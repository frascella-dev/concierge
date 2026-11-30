<?php

/**
 * Authorization codes, access tokens, refresh tokens and personal tokens.
 *
 * Tokens are 256-bit random strings with a readable prefix (cnc_at_, cnc_rt_, cnc_pat_, so
 * secret scanners can spot a leaked one). Only an HMAC of each is stored, keyed with the
 * site's salts: a database dump reveals no usable token, and changing the salts ends them all.
 *
 * Refresh tokens rotate: each use returns a new one and spends the old. Presenting a spent
 * refresh token means it leaked, so the whole connection is revoked (OAuth 2.1 §4.3.1).
 */

declare(strict_types=1);

namespace Concierge\OAuth;

use Concierge\Install\Installer;
use Concierge\Settings;
use WP_Error;

final class Tokens
{
    public const CODE_TTL = 120;

    public static function hash(string $token): string
    {
        return hash_hmac('sha256', $token, wp_salt('auth') . 'concierge-token');
    }

    /** @param array<string,mixed> $data */
    public static function issue(int $grant_id, string $type, int $ttl, array $data = []): string
    {
        global $wpdb;
        $prefix = ['code' => 'cnc_code_', 'access' => 'cnc_at_', 'refresh' => 'cnc_rt_', 'pat' => 'cnc_pat_'][$type];
        $token = $prefix . Clients::random(32);
        $wpdb->insert(Installer::table('tokens'), [
            'grant_id' => $grant_id,
            'type' => $type,
            'token_hash' => self::hash($token),
            'data' => $data === [] ? null : wp_json_encode($data),
            'created_at' => current_time('mysql', true),
            'expires_at' => $ttl > 0 ? gmdate('Y-m-d H:i:s', time() + $ttl) : null,
        ]);
        return $token;
    }

    /** @return array<string,mixed>|null the stored token, whatever its state */
    public static function find(string $token, string $type): ?array
    {
        global $wpdb;
        $table = Installer::table('tokens');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE token_hash = %s AND type = %s", self::hash($token), $type), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['grant_id'] = (int) $row['grant_id'];
        $row['data'] = $row['data'] ? (json_decode((string) $row['data'], true) ?: []) : [];
        return $row;
    }

    /** @param array<string,mixed> $row */
    public static function usable(array $row): bool
    {
        return $row['revoked_at'] === null && $row['used_at'] === null
            && ($row['expires_at'] === null || strtotime($row['expires_at'] . ' UTC') > time());
    }

    public static function spend(int $id): bool
    {
        global $wpdb;
        $table = Installer::table('tokens');
        // Atomic: of two concurrent uses, only one marks it.
        return (bool) $wpdb->query($wpdb->prepare("UPDATE {$table} SET used_at = %s WHERE id = %d AND used_at IS NULL", current_time('mysql', true), $id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * The connection behind a Bearer token presented to the MCP endpoint.
     *
     * @return array<string,mixed>|WP_Error
     */
    public static function authenticate(string $token, string $resource): array|WP_Error
    {
        $type = str_starts_with($token, 'cnc_pat_') ? 'pat' : 'access';
        $row = self::find($token, $type);
        if (!$row || !self::usable($row)) {
            return new WP_Error('invalid_token', 'The access token is invalid or expired.');
        }
        if ($type === 'access' && !self::same_resource((string) ($row['data']['resource'] ?? ''), $resource)) {
            return new WP_Error('invalid_token', 'The access token was issued for another resource.');
        }
        $grant = Grants::active($row['grant_id']);
        if (!$grant) {
            return new WP_Error('invalid_token', 'This connection was revoked or has expired.');
        }
        Grants::touch($grant);
        return $grant;
    }

    /**
     * Access and refresh tokens for a connection: the token endpoint's response body.
     *
     * @return array<string,mixed>
     */
    public static function pair(array $grant, string $client_id, string $resource): array
    {
        $access_ttl = max(300, (int) Settings::get('access_ttl'));
        $refresh_ttl = max(HOUR_IN_SECONDS, (int) Settings::get('refresh_ttl'));
        if ($grant['expires_at'] !== null) {
            $left = strtotime($grant['expires_at'] . ' UTC') - time();
            $access_ttl = max(1, min($access_ttl, $left));
            $refresh_ttl = max(1, min($refresh_ttl, $left));
        }
        $data = ['client_id' => $client_id, 'resource' => $resource];
        return [
            'access_token' => self::issue((int) $grant['id'], 'access', $access_ttl, $data),
            'token_type' => 'Bearer',
            'expires_in' => $access_ttl,
            'refresh_token' => self::issue((int) $grant['id'], 'refresh', $refresh_ttl, $data),
            'scope' => implode(' ', $grant['scopes']),
        ];
    }

    public static function same_resource(string $a, string $b): bool
    {
        $normalize = static function (string $url): string {
            $parts = wp_parse_url(trim($url));
            if (!is_array($parts)) {
                return '';
            }
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $query = isset($parts['query']) ? '?' . $parts['query'] : '';
            return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '')) . $port . untrailingslashit($parts['path'] ?? '') . $query;
        };
        return $a !== '' && $normalize($a) === $normalize($b);
    }

    /** Revokes one token, by its value (RFC 7009). A refresh token ends its connection. */
    public static function revoke(string $token): void
    {
        foreach (['access', 'refresh', 'pat'] as $type) {
            $row = self::find($token, $type);
            if (!$row) {
                continue;
            }
            if ($type === 'access') {
                global $wpdb;
                $wpdb->update(Installer::table('tokens'), ['revoked_at' => current_time('mysql', true)], ['id' => $row['id']]);
            } else {
                Grants::revoke($row['grant_id']);
            }
            return;
        }
    }

    /** Daily: forgets codes and tokens that expired or were spent more than a week ago. */
    public static function prune(): void
    {
        global $wpdb;
        $table = Installer::table('tokens');
        $cutoff = gmdate('Y-m-d H:i:s', time() - WEEK_IN_SECONDS);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE (expires_at IS NOT NULL AND expires_at < %s) OR (used_at IS NOT NULL AND used_at < %s) OR (revoked_at IS NOT NULL AND revoked_at < %s)", $cutoff, $cutoff, $cutoff));
        Clients::prune();
    }
}

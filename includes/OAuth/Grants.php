<?php

/**
 * Connections: one person allowed one client (or a personal token) a set of scopes.
 *
 * Tokens belong to a connection; revoking the connection ends them all at once. The
 * scopes live on the connection, so narrowing it applies to tokens already issued.
 */

declare(strict_types=1);

namespace Concierge\OAuth;

use Concierge\Install\Installer;
use Concierge\Policy\Access;

final class Grants
{
    /**
     * Creates the connection, or refreshes the existing one when the same person authorizes
     * the same client again (reconnecting does not pile up connections).
     *
     * @param list<string> $scopes
     */
    public static function upsert(int $user_id, string $type, string $client_id, string $name, array $scopes, string $resource, ?int $expires_at): int
    {
        global $wpdb;
        $table = Installer::table('grants');
        $now = current_time('mysql', true);
        $expires = $expires_at ? gmdate('Y-m-d H:i:s', $expires_at) : null;
        if ($type === 'oauth') {
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE user_id = %d AND client_id = %s AND type = 'oauth' AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > %s) ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $user_id,
                $client_id,
                $now
            ));
            if ($existing > 0) {
                $wpdb->update($table, ['scopes' => implode(' ', $scopes), 'name' => $name, 'resource' => $resource, 'expires_at' => $expires], ['id' => $existing]);
                return $existing;
            }
        }
        $wpdb->insert($table, [
            'user_id' => $user_id,
            'type' => $type,
            'client_id' => $client_id,
            'name' => mb_substr($name, 0, 200),
            'scopes' => implode(' ', $scopes),
            'resource' => $resource,
            'created_at' => $now,
            'expires_at' => $expires,
        ]);
        return (int) $wpdb->insert_id;
    }

    /** @return array<string,mixed>|null an active connection */
    public static function active(int $id): ?array
    {
        $grant = self::get($id);
        if (!$grant || $grant['revoked_at'] !== null) {
            return null;
        }
        if ($grant['expires_at'] !== null && strtotime($grant['expires_at'] . ' UTC') <= time()) {
            return null;
        }
        return $grant;
    }

    /** @return array<string,mixed>|null */
    public static function get(int $id): ?array
    {
        global $wpdb;
        $table = Installer::table('grants');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ? self::decode($row) : null;
    }

    /**
     * @return list<array<string,mixed>> the active connections of a user (all users: 0)
     */
    public static function for_user(int $user_id = 0, bool $include_inactive = false): array
    {
        global $wpdb;
        $table = Installer::table('grants');
        $where = $include_inactive ? '1=1' : 'revoked_at IS NULL AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())';
        if ($user_id > 0) {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d AND {$where} ORDER BY COALESCE(last_used_at, created_at) DESC", $user_id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        } else {
            $rows = $wpdb->get_results("SELECT * FROM {$table} WHERE {$where} ORDER BY COALESCE(last_used_at, created_at) DESC LIMIT 500", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        return array_map([self::class, 'decode'], $rows ?: []);
    }

    public static function revoke(int $id): bool
    {
        global $wpdb;
        $now = current_time('mysql', true);
        $updated = $wpdb->update(Installer::table('grants'), ['revoked_at' => $now], ['id' => $id, 'revoked_at' => null]);
        $tokens = Installer::table('tokens');
        $wpdb->query($wpdb->prepare("UPDATE {$tokens} SET revoked_at = %s WHERE grant_id = %d AND revoked_at IS NULL", $now, $id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        /** Fires when a connection is revoked. */
        do_action('concierge_grant_revoked', $id);
        return (bool) $updated;
    }

    /** Revokes every connection (of one user, or of everyone). @return int how many */
    public static function revoke_all(int $user_id = 0): int
    {
        $count = 0;
        foreach (self::for_user($user_id) as $grant) {
            if (self::revoke((int) $grant['id'])) {
                $count++;
            }
        }
        return $count;
    }

    /** Remembers when and from where a connection was last used (at most once a minute). */
    public static function touch(array $grant): void
    {
        global $wpdb;
        $last = $grant['last_used_at'] ? strtotime($grant['last_used_at'] . ' UTC') : 0;
        if ($last > time() - MINUTE_IN_SECONDS) {
            return;
        }
        $wpdb->update(Installer::table('grants'), ['last_used_at' => current_time('mysql', true), 'last_ip' => Access::client_ip()], ['id' => (int) $grant['id']]);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function decode(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['scopes'] = array_values(array_filter(explode(' ', (string) $row['scopes'])));
        if ($row['type'] === 'oauth') {
            $client = Clients::get((string) $row['client_id']);
            $row['client_name'] = $client ? Clients::identity($client)['name'] : ($row['name'] ?: $row['client_id']);
            $row['verified'] = $client ? Clients::is_verified($client) : false;
        } else {
            $row['client_name'] = $row['name'] ?: __('Personal token', 'concierge');
            $row['verified'] = true;
        }
        return $row;
    }
}

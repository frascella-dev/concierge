<?php

/**
 * The audit log: one row per tool call, kept for the days the settings say.
 */

declare(strict_types=1);

namespace Concierge\Audit;

use Concierge\Abilities\Tool;
use Concierge\Connection;
use Concierge\Install\Installer;
use Concierge\Policy\Access;
use Concierge\Settings;

final class Logger
{
    /** @param array<string,mixed> $input */
    public static function record(Tool $tool, Connection $connection, array $input, string $status, ?\WP_Error $error, int $duration_ms): int
    {
        global $wpdb;

        $arguments = null;
        if (Settings::get('log_arguments')) {
            $json = wp_json_encode(Redactor::redact($input, 300), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $arguments = is_string($json) ? mb_substr($json, 0, 8000) : null;
        }

        $objects = ChangeSet::touched();
        $inserted = $wpdb->insert(Installer::table('log'), [
            'created_at' => current_time('mysql', true),
            'user_id' => $connection->user_id,
            'grant_id' => $connection->grant_id,
            'client' => mb_substr($connection->client, 0, 200),
            'channel' => $connection->channel,
            'tool' => $tool->mcp_name(),
            'status' => $status,
            'arguments' => $arguments,
            'message' => $error ? mb_substr($error->get_error_code() . ': ' . $error->get_error_message() . (is_array($error->get_error_data()) && isset($error->get_error_data()['detail']) ? ' — ' . (string) $error->get_error_data()['detail'] : ''), 0, 1000) : null,
            'objects' => $objects === [] ? null : implode(',', array_slice($objects, 0, 100)),
            'duration_ms' => $duration_ms,
            'ip' => $connection->channel === 'cli' ? '' : Access::client_ip(),
        ]);
        return $inserted ? (int) $wpdb->insert_id : 0;
    }

    /**
     * @param array{user_id?:int,grant_id?:int,tool?:string,status?:string,object?:string,since?:string,page?:int,per_page?:int} $filters
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function query(array $filters = []): array
    {
        global $wpdb;
        $table = Installer::table('log');
        $where = ['1=1'];
        $args = [];
        foreach (['user_id' => '%d', 'grant_id' => '%d', 'tool' => '%s', 'status' => '%s'] as $key => $format) {
            if (!empty($filters[$key])) {
                $where[] = "{$key} = {$format}";
                $args[] = $filters[$key];
            }
        }
        if (!empty($filters['object'])) {
            $where[] = 'FIND_IN_SET(%s, objects)';
            $args[] = $filters['object'];
        }
        if (!empty($filters['since'])) {
            $where[] = 'created_at >= %s';
            $args[] = $filters['since'];
        }
        $per_page = max(1, min(200, (int) ($filters['per_page'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $sql_where = implode(' AND ', $where);

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name and placeholders built above
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$sql_where}", $args) : "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}");
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d",
            array_merge($args, [$per_page, ($page - 1) * $per_page])
        ), ARRAY_A);
        // phpcs:enable

        $changes = ChangeSet::for_logs(array_map(static fn ($r) => (int) $r['id'], $rows ?: []));
        $items = [];
        foreach ($rows ?: [] as $row) {
            $row['id'] = (int) $row['id'];
            $row['user_id'] = (int) $row['user_id'];
            $row['grant_id'] = (int) $row['grant_id'];
            $row['duration_ms'] = (int) $row['duration_ms'];
            $row['arguments'] = $row['arguments'] ? json_decode($row['arguments'], true) : null;
            $row['objects'] = $row['objects'] ? explode(',', $row['objects']) : [];
            $row['changes'] = $changes[$row['id']] ?? [];
            $items[] = $row;
        }
        return ['items' => $items, 'total' => $total];
    }

    /** Daily: drops rows older than the retention, and their changes. */
    public static function prune(): void
    {
        global $wpdb;
        $days = (int) Settings::get('log_retention');
        if ($days <= 0) {
            return;
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $log = Installer::table('log');
        $changes = Installer::table('changes');
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query($wpdb->prepare("DELETE FROM {$changes} WHERE created_at < %s", $cutoff));
        $wpdb->query($wpdb->prepare("DELETE FROM {$log} WHERE created_at < %s", $cutoff));
        // phpcs:enable
    }
}

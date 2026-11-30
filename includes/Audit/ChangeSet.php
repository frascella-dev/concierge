<?php

/**
 * What one tool call changed, before and after, kept so it can be put back.
 *
 * Tools call record() with snapshots taken by Snapshot; the executor writes them once the
 * call's log row exists. Reverting goes through Revert, which restores the "before" state
 * and refuses when the object changed again since (unless forced).
 */

declare(strict_types=1);

namespace Concierge\Audit;

use Concierge\Install\Installer;

final class ChangeSet
{
    /** @var list<array{type:string,id:string,summary:string,before:mixed,after:mixed}> */
    private static array $pending = [];
    /** @var list<string> */
    private static array $touched = [];

    public static function begin(): void
    {
        self::$pending = [];
        self::$touched = [];
    }

    public static function record(string $type, int|string $id, mixed $before, mixed $after, string $summary = ''): void
    {
        self::$pending[] = ['type' => $type, 'id' => (string) $id, 'summary' => $summary, 'before' => $before, 'after' => $after];
        self::touch($type, $id);
    }

    public static function touch(string $type, int|string $id): void
    {
        $key = $type . ':' . $id;
        if (!in_array($key, self::$touched, true)) {
            self::$touched[] = $key;
        }
    }

    /** @return list<string> */
    public static function touched(): array
    {
        return self::$touched;
    }

    /** @return list<int> the ids of the written changes */
    public static function commit(int $log_id): array
    {
        global $wpdb;
        $ids = [];
        foreach (self::$pending as $change) {
            $wpdb->insert(Installer::table('changes'), [
                'log_id' => $log_id,
                'object_type' => $change['type'],
                'object_ref' => $change['id'],
                'summary' => mb_substr($change['summary'], 0, 255),
                'before_state' => self::encode($change['before']),
                'after_state' => self::encode($change['after']),
                'created_at' => current_time('mysql', true),
            ]);
            if ($wpdb->insert_id) {
                $ids[] = (int) $wpdb->insert_id;
            }
        }
        self::$pending = [];
        self::$touched = [];
        return $ids;
    }

    /** @return array<string,mixed>|null */
    public static function get(int $id): ?array
    {
        global $wpdb;
        $table = Installer::table('changes');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ? self::decode_row($row) : null;
    }

    /**
     * @param list<int> $log_ids
     * @return array<int,list<array<string,mixed>>> keyed by log id, without the states
     */
    public static function for_logs(array $log_ids): array
    {
        global $wpdb;
        if ($log_ids === []) {
            return [];
        }
        $table = Installer::table('changes');
        $in = implode(',', array_map('intval', $log_ids));
        $rows = $wpdb->get_results("SELECT id, log_id, object_type, object_ref, summary, created_at, reverted_at FROM {$table} WHERE log_id IN ({$in}) ORDER BY id", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[(int) $row['log_id']][] = [
                'id' => (int) $row['id'],
                'object' => $row['object_type'] . ':' . $row['object_ref'],
                'summary' => $row['summary'],
                'reverted' => $row['reverted_at'] !== null,
            ];
        }
        return $out;
    }

    public static function mark_reverted(int $id): void
    {
        global $wpdb;
        $wpdb->update(Installer::table('changes'), [
            'reverted_at' => current_time('mysql', true),
            'reverted_by' => get_current_user_id(),
        ], ['id' => $id]);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function decode_row(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['log_id'] = (int) $row['log_id'];
        $row['before'] = $row['before_state'] !== null ? json_decode((string) $row['before_state'], true) : null;
        $row['after'] = $row['after_state'] !== null ? json_decode((string) $row['after_state'], true) : null;
        unset($row['before_state'], $row['after_state']);
        return $row;
    }

    private static function encode(mixed $state): ?string
    {
        if ($state === null) {
            return null;
        }
        $json = wp_json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : null;
    }
}

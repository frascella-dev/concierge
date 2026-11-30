<?php

/**
 * Read-only database access for the developer tools.
 *
 * A query must be one SELECT, SHOW, DESCRIBE, EXPLAIN or WITH … SELECT statement, without
 * comments or writes. It runs on a connection of its own inside a READ ONLY transaction
 * that is rolled back, with a time limit and a row limit; secret columns and the values of
 * secret options and meta are masked.
 */

declare(strict_types=1);

namespace Concierge\Developer;

use Concierge\Audit\Redactor;
use WP_Error;

final class Database
{
    public const MAX_ROWS = 500;

    /** @return list<array<string,mixed>> */
    public static function tables(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($wpdb->base_prefix) . '%'), ARRAY_A) ?: [];
        return array_map(static fn ($r) => [
            'table' => $r['Name'],
            'engine' => $r['Engine'],
            'rows' => (int) $r['Rows'],
            'size_kb' => (int) round(((int) $r['Data_length'] + (int) $r['Index_length']) / 1024),
            'collation' => $r['Collation'],
        ], $rows);
    }

    /** @return array<string,mixed>|WP_Error */
    public static function table(string $name): array|WP_Error
    {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9_$]+$/', $name) || !in_array($name, array_column(self::tables(), 'table'), true)) {
            return new WP_Error('not_found', sprintf('No table "%s" in this site\'s database.', $name), ['status' => 404]);
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the name is checked against SHOW TABLE STATUS above
        $columns = $wpdb->get_results("SHOW FULL COLUMNS FROM `{$name}`", ARRAY_A) ?: [];
        $indexes = $wpdb->get_results("SHOW INDEX FROM `{$name}`", ARRAY_A) ?: [];
        // phpcs:enable
        $keys = [];
        foreach ($indexes as $index) {
            $keys[$index['Key_name']]['unique'] = (int) $index['Non_unique'] === 0;
            $keys[$index['Key_name']]['columns'][] = $index['Column_name'];
        }
        return [
            'table' => $name,
            'columns' => array_map(static fn ($c) => ['name' => $c['Field'], 'type' => $c['Type'], 'null' => $c['Null'] === 'YES', 'key' => $c['Key'], 'default' => $c['Default'], 'extra' => $c['Extra']], $columns),
            'indexes' => $keys,
        ];
    }

    /** The query without string literals, quoted identifiers and numbers: what checks look at. */
    private static function skeleton(string $sql): string
    {
        return (string) preg_replace(["/'(?:[^'\\\\]|\\\\.|'')*'/s", '/"(?:[^"\\\\]|\\\\.|"")*"/s', '/`(?:[^`]|``)*`/s'], ["''", '""', '``'], $sql);
    }

    /** Why a query is refused, or null. */
    public static function refusal(string $sql): ?string
    {
        $sql = trim($sql);
        $sql = (string) preg_replace('/;\s*$/', '', $sql);
        if ($sql === '') {
            return 'The query is empty.';
        }
        $bare = strtolower(self::skeleton($sql));
        if (preg_match('/\/\*|--|#/', $bare)) {
            return 'Comments are not allowed in queries.';
        }
        if (str_contains($bare, ';')) {
            return 'Only one statement per call.';
        }
        if (!preg_match('/^\s*\(?\s*(select|show|describe|desc|explain|with)\b/', $bare)) {
            return 'Only SELECT, SHOW, DESCRIBE, EXPLAIN and WITH … SELECT queries are allowed: the database is read-only here.';
        }
        if (preg_match('/\b(insert|update|delete|replace|drop|alter|create|truncate|rename|grant|revoke|lock|unlock|call|load|handler|kill|shutdown|flush|reset|purge|install|uninstall|prepare|execute|deallocate|optimize|repair|analyze|set)\b/', $bare, $m) && !preg_match('/^\s*(show|describe|desc)\b/', $bare)) {
            return sprintf('"%s" is not allowed: the database is read-only here.', strtoupper($m[1]));
        }
        if (preg_match('/\binto\s+(outfile|dumpfile|@)|\b(load_file|sleep|benchmark|get_lock|release_lock|sys_exec|sys_eval|pg_sleep)\s*\(|\bfor\s+update\b|\block\s+in\s+share\s+mode\b/', $bare, $m)) {
            return sprintf('"%s" is not allowed.', trim($m[0]));
        }
        $raw = strtolower(str_replace('`', '', $sql));
        if (preg_match('/\b(mysql|performance_schema|sys)\s*\.\s*\w/', $raw)) {
            return 'Only this site\'s tables and information_schema can be queried.';
        }
        // Credentials are never queried, under any alias.
        if (preg_match('/\b(user_pass|user_activation_key|session_tokens|_?application_passwords|recovery_keys)\b/', $raw, $m)) {
            return sprintf('"%s" holds credentials and is never queried.', $m[1]);
        }
        // Functions that would disguise a secret so masking cannot recognise it.
        if (preg_match('/\b(hex|unhex|to_base64|from_base64|aes_encrypt|aes_decrypt|des_encrypt|des_decrypt|encode|decode|compress|uncompress|reverse|conv|bin|oct|char|ord|ascii|soundex|weight_string|quote|elt|make_set|export_set|insert|lpad|rpad|translate|regexp_replace|replace)\s*\(/', $bare, $m)) {
            return sprintf('%s() is not allowed in these queries.', strtoupper($m[1]));
        }
        // Looking up secret options or meta by name ("…_api_key", "%secret%").
        preg_match_all("/'((?:[^'\\\\]|\\\\.|'')*)'/s", $sql, $literals);
        foreach ($literals[1] as $literal) {
            $name = trim(str_replace(['%', '_\\', '\\_'], ['', '_', '_'], strtolower($literal)), '_ ');
            if ($name !== '' && preg_match('/^[a-z0-9_\-]+$/', $name) && Redactor::is_secret_key($name)) {
                return sprintf('"%s" looks like the name of a secret (key, token, password): such values are never queried.', $literal);
            }
        }
        return null;
    }

    /** Adds or caps a trailing LIMIT on SELECTs. */
    public static function limited(string $sql, int $max): string
    {
        $sql = (string) preg_replace('/;\s*$/', '', trim($sql));
        if (!preg_match('/^\s*\(?\s*(select|with)\b/i', $sql)) {
            return $sql;
        }
        if (preg_match('/\blimit\s+(\d+)(?:\s*,\s*(\d+))?(\s+offset\s+\d+)?\s*$/i', $sql, $m, PREG_UNMATCHED_AS_NULL)) {
            $two = $m[2] !== null; // LIMIT offset, count
            $count = (int) ($two ? $m[2] : $m[1]);
            if ($count <= $max) {
                return $sql;
            }
            $limit = $two ? $m[1] . ', ' . ($max + 1) : ($max + 1) . ($m[3] ?? '');
            return (string) preg_replace('/\blimit\s+\d+(?:\s*,\s*\d+)?(\s+offset\s+\d+)?\s*$/i', 'LIMIT ' . $limit, $sql);
        }
        return $sql . ' LIMIT ' . ($max + 1);
    }

    /** @return array<string,mixed>|WP_Error */
    public static function query(string $sql, int $max_rows = 200): array|WP_Error
    {
        $refusal = self::refusal($sql);
        if ($refusal !== null) {
            return new WP_Error('query_refused', $refusal, ['status' => 400]);
        }
        $max_rows = max(1, min(self::MAX_ROWS, $max_rows));
        $sql = self::limited($sql, $max_rows);

        // A connection of its own: its read-only transaction cannot touch the site's.
        $db = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $db->suppress_errors(true);
        $db->show_errors(false);
        if (!$db->check_connection(false)) {
            return new WP_Error('db_unavailable', 'Could not open a database connection.');
        }
        $db->query('SET SESSION max_execution_time = 5000'); // MySQL, milliseconds.
        $db->query('SET SESSION max_statement_time = 5'); // MariaDB, seconds.
        $db->query('START TRANSACTION READ ONLY');
        $started = microtime(true);
        $rows = $db->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a validated read-only statement, by design
        $error = $db->last_error;
        $db->query('ROLLBACK');
        $db->close();
        if ($error !== '') {
            return new WP_Error('query_error', 'MySQL: ' . $error, ['status' => 400]);
        }
        $rows = is_array($rows) ? $rows : [];
        $truncated = count($rows) > $max_rows;
        $rows = array_slice($rows, 0, $max_rows);
        $secrets = self::secret_values();
        return [
            'query' => $sql,
            'rows' => array_map(static fn (array $row): array => self::redact_values(self::redact_row($row), $secrets), $rows),
            'count' => count($rows),
            'truncated' => $truncated ? sprintf('More than %d rows: add a narrower WHERE or a LIMIT/OFFSET.', $max_rows) : null,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /**
     * The values of secret options and meta (keys, tokens, passwords), to mask them in
     * results whatever the query called the column.
     *
     * @return array<string,true>
     */
    public static function secret_values(): array
    {
        global $wpdb;
        $out = [];
        $add = static function (mixed $value) use (&$out, &$add): void {
            if (is_array($value) || is_object($value)) {
                foreach ((array) $value as $v) {
                    $add($v);
                }
                return;
            }
            if (is_string($value) && strlen($value) >= 8) {
                $out[$value] = true;
            }
        };
        $sources = [
            [$wpdb->options, 'option_name', 'option_value'],
            [$wpdb->usermeta, 'meta_key', 'meta_value'],
            [$wpdb->postmeta, 'meta_key', 'meta_value'],
        ];
        foreach ($sources as [$table, $key_column, $value_column]) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table and column names
            $names = $wpdb->get_col("SELECT DISTINCT {$key_column} FROM {$table} LIMIT 20000") ?: [];
            $secret = array_values(array_filter($names, static fn ($n) => is_string($n) && Redactor::is_secret_key($n)));
            foreach (array_chunk($secret, 100) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
                foreach ($wpdb->get_col($wpdb->prepare("SELECT {$value_column} FROM {$table} WHERE {$key_column} IN ({$placeholders}) LIMIT 2000", $chunk)) ?: [] as $value) {
                    $add($value);
                    $add(maybe_unserialize($value));
                }
            }
            // phpcs:enable
        }
        return $out;
    }

    /**
     * Masks cells that hold a secret value, or a piece of one.
     *
     * @param array<string,mixed> $row
     * @param array<string,true> $secrets
     * @return array<string,mixed>
     */
    public static function redact_values(array $row, array $secrets): array
    {
        if ($secrets === []) {
            return $row;
        }
        foreach ($row as $column => $value) {
            if (!is_string($value) || strlen($value) < 8 || $value === '[redacted]') {
                continue;
            }
            if (isset($secrets[$value])) {
                $row[$column] = '[redacted]';
                continue;
            }
            foreach ($secrets as $secret => $_) {
                if (str_contains($value, (string) $secret) || str_contains((string) $secret, $value)) {
                    $row[$column] = '[redacted]';
                    break;
                }
            }
        }
        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function redact_row(array $row): array
    {
        $secret_pair = false;
        foreach (['option_name', 'meta_key', 'name', 'setting', 'key'] as $name_column) {
            if (isset($row[$name_column]) && is_string($row[$name_column]) && Redactor::is_secret_key($row[$name_column])) {
                $secret_pair = true;
            }
        }
        foreach ($row as $column => $value) {
            if ($value === null) {
                continue;
            }
            $col = strtolower((string) $column);
            if (Redactor::is_secret_key($col) || ($secret_pair && in_array($col, ['option_value', 'meta_value', 'value'], true))) {
                $row[$column] = '[redacted]';
            } elseif (is_string($value) && strlen($value) > 4000) {
                $row[$column] = substr($value, 0, 4000) . '… [' . strlen($value) . ' bytes]';
            }
        }
        return $row;
    }
}

<?php

/**
 * Tables, migrations and the rewrite rules for the discovery documents.
 *
 * The schema is versioned in an option of its own: every request compares it with
 * SCHEMA_VERSION and runs dbDelta only when they differ, so an update through FTP or Git
 * (no activation hook) still migrates.
 */

declare(strict_types=1);

namespace Concierge\Install;

final class Installer
{
    public const SCHEMA_VERSION = '4';
    private const SCHEMA_OPTION = 'concierge_schema';

    public static function activate(): void
    {
        self::migrate();
        if (!wp_next_scheduled('concierge_daily')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'concierge_daily');
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('concierge_daily');
        flush_rewrite_rules(false);
    }

    public static function maybe_migrate(): void
    {
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            self::migrate();
        }
    }

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'concierge_' . $name;
    }

    public static function migrate(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $clients = self::table('clients');
        $grants = self::table('grants');
        $tokens = self::table('tokens');
        $log = self::table('log');
        $changes = self::table('changes');

        // 0.3: object_id became object_ref. wpdb treats any column named object_id as an
        // integer, which turned text keys (option names, plugin files) into 0.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $changes)) === $changes
            && $wpdb->get_var("SHOW COLUMNS FROM {$changes} LIKE 'object_id'")) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query("ALTER TABLE {$changes} CHANGE object_id object_ref varchar(191) NOT NULL"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query("ALTER TABLE {$changes} DROP INDEX object"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        // Registered or discovered OAuth clients (DCR, CIMD, or created by hand).
        dbDelta("CREATE TABLE {$clients} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            client_id varchar(255) NOT NULL,
            secret_hash char(64) DEFAULT NULL,
            name varchar(200) NOT NULL DEFAULT '',
            type varchar(10) NOT NULL DEFAULT 'dcr',
            redirect_uris longtext NOT NULL,
            metadata longtext NULL,
            created_at datetime NOT NULL,
            fetched_at datetime NULL,
            last_used_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY client_id (client_id(191))
        ) {$charset};");

        // A connection: one person allowed one client (or a personal token) these scopes.
        dbDelta("CREATE TABLE {$grants} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            type varchar(10) NOT NULL DEFAULT 'oauth',
            client_id varchar(255) NOT NULL DEFAULT '',
            name varchar(200) NOT NULL DEFAULT '',
            scopes text NOT NULL,
            resource varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            expires_at datetime NULL,
            last_used_at datetime NULL,
            last_ip varchar(45) NOT NULL DEFAULT '',
            revoked_at datetime NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY client_id (client_id(191))
        ) {$charset};");

        // Codes, access, refresh and personal tokens: only their HMAC is kept.
        dbDelta("CREATE TABLE {$tokens} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            grant_id bigint(20) unsigned NOT NULL,
            type varchar(10) NOT NULL,
            token_hash char(64) NOT NULL,
            data longtext NULL,
            created_at datetime NOT NULL,
            expires_at datetime NULL,
            used_at datetime NULL,
            revoked_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY grant_id (grant_id),
            KEY expires_at (expires_at)
        ) {$charset};");

        // Every tool call: who, through which connection, what, how it went.
        dbDelta("CREATE TABLE {$log} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            grant_id bigint(20) unsigned NOT NULL DEFAULT 0,
            client varchar(200) NOT NULL DEFAULT '',
            channel varchar(10) NOT NULL DEFAULT 'mcp',
            tool varchar(191) NOT NULL,
            status varchar(10) NOT NULL,
            arguments longtext NULL,
            message text NULL,
            objects text NULL,
            duration_ms int(10) unsigned NOT NULL DEFAULT 0,
            ip varchar(45) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY user_id (user_id),
            KEY tool (tool),
            KEY grant_id (grant_id)
        ) {$charset};");

        // What a write changed, before and after, so it can be put back.
        dbDelta("CREATE TABLE {$changes} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            log_id bigint(20) unsigned NOT NULL DEFAULT 0,
            object_type varchar(40) NOT NULL,
            object_ref varchar(191) NOT NULL,
            summary varchar(255) NOT NULL DEFAULT '',
            before_state longtext NULL,
            after_state longtext NULL,
            created_at datetime NOT NULL,
            reverted_at datetime NULL,
            reverted_by bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY log_id (log_id),
            KEY object (object_type, object_ref(100))
        ) {$charset};");

        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, true);
    }

    /** Drops everything Concierge stored. Called by uninstall.php when the setting allows it. */
    public static function uninstall(): void
    {
        global $wpdb;
        foreach (['clients', 'grants', 'tokens', 'log', 'changes'] as $name) {
            $table = self::table($name);
            $wpdb->query("DROP TABLE IF EXISTS {$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        delete_option(self::SCHEMA_OPTION);
        delete_option(CONCIERGE_OPTION);
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%concierge\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%concierge\\_%'");
    }
}

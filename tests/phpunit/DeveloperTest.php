<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Developer\Cli;
use Concierge\Developer\Database;
use Concierge\Developer\Files;
use Concierge\Settings;

final class DeveloperTest extends TestCase
{
    private string $plugin_dir = '';

    public function set_up(): void
    {
        parent::set_up();
        Settings::update(['modules' => array_merge(Settings::get('modules'), ['developer' => true])]);
        $this->plugin_dir = WP_PLUGIN_DIR . '/concierge-dev-test';
        wp_mkdir_p($this->plugin_dir);
    }

    public function tear_down(): void
    {
        foreach (glob($this->plugin_dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->plugin_dir)) {
            rmdir($this->plugin_dir);
        }
        remove_all_filters('concierge_developer_unlocked');
        parent::tear_down();
    }

    private function unlock(bool $eval = false): void
    {
        add_filter('concierge_developer_unlocked', static fn ($on, $constant) => $constant === 'CONCIERGE_DEVELOPER' || $eval, 10, 2);
    }

    public function test_module_is_off_by_default_and_admin_only(): void
    {
        Settings::update(['modules' => array_merge(Settings::get('modules'), ['developer' => false])]);
        $this->assertSame('concierge_tool_disabled', $this->error_code('fs_list'));
        Settings::update(['modules' => array_merge(Settings::get('modules'), ['developer' => true])]);
        $this->assertSame('concierge_forbidden', $this->error_code('fs_list', [], self::$editor));
        $this->assertSame('insufficient_scope', $this->error_code('fs_list', [], 0, ['content:read', 'site:manage']));
    }

    public function test_secrets_are_never_read_or_listed(): void
    {
        $this->assertSame('secret_file', $this->error_code('fs_read', ['path' => 'wp-config.php']));
        $this->assertSame('outside_root', $this->error_code('fs_read', ['path' => '../../../etc/passwd']));
        foreach (['.env', 'backup.sql', 'wp-content/debug.log', 'wp-content/updraft/x.php', '.git/config', 'key.pem'] as $path) {
            $this->assertTrue(Files::is_secret($path), $path);
        }
        $listing = $this->ok('fs_list', ['path' => '', 'hidden' => true]);
        $this->assertNotContains('wp-config.php', array_column($listing['items'], 'path'));
        $read = $this->ok('fs_read', ['path' => 'wp-includes/version.php', 'offset' => 1, 'limit' => 5]);
        $this->assertSame(5, $read['to']);
        $this->assertStringContainsString('<?php', $read['content']);
    }

    public function test_search(): void
    {
        file_put_contents($this->plugin_dir . '/a.php', "<?php\n// find me: needle_42\n");
        $result = $this->ok('fs_search', ['pattern' => 'needle_42', 'path' => 'wp-content/plugins/concierge-dev-test']);
        $this->assertSame(2, $result['matches'][0]['line']);
    }

    public function test_writes_need_the_constant(): void
    {
        $this->assertSame('concierge_locked', $this->error_code('fs_write', ['path' => 'wp-content/plugins/concierge-dev-test/x.php', 'content' => '<?php']));
        $this->assertSame('concierge_locked', $this->error_code('wpcli_run', ['command' => 'option get blogname']));
        $this->unlock();
        $this->assertSame('concierge_locked', $this->error_code('php_eval', ['code' => 'return 1;']));
    }

    public function test_write_edit_lint_and_undo(): void
    {
        $this->unlock();
        $path = 'wp-content/plugins/concierge-dev-test/helper.php';
        $created = $this->call('fs_write', ['path' => $path, 'content' => "<?php\nfunction concierge_dev_test() { return 1; }\n"]);
        $this->assertTrue($created->ok(), (string) $created->error()?->get_error_message());
        $this->assertTrue($created->result['created']);

        $this->assertSame('syntax_error', $this->error_code('fs_write', ['path' => $path, 'content' => "<?php\nfunction broken( {\n"]));
        $this->assertStringContainsString('return 1;', (string) file_get_contents($this->plugin_dir . '/helper.php'));

        $edited = $this->call('fs_edit', ['path' => $path, 'edits' => [['find' => 'return 1;', 'replace' => 'return 2;']]]);
        $this->assertTrue($edited->ok());
        $this->assertStringContainsString('return 2;', (string) file_get_contents($this->plugin_dir . '/helper.php'));
        $this->assertSame('not_found', $this->error_code('fs_edit', ['path' => $path, 'edits' => [['find' => 'nope', 'replace' => 'x']]]));

        $this->ok('change_revert', ['log_id' => $edited->log_id]);
        $this->assertStringContainsString('return 1;', (string) file_get_contents($this->plugin_dir . '/helper.php'));
        $this->ok('change_revert', ['log_id' => $created->log_id]);
        $this->assertFileDoesNotExist($this->plugin_dir . '/helper.php');
    }

    public function test_write_boundaries(): void
    {
        $this->unlock();
        $this->assertSame('outside_root', $this->error_code('fs_write', ['path' => 'wp-content/uploads/shell.php', 'content' => '<?php']));
        $this->assertSame('outside_root', $this->error_code('fs_write', ['path' => 'index.php', 'content' => '<?php']));
        $this->assertSame('forbidden', $this->error_code('fs_write', ['path' => CONCIERGE_DIR . 'concierge.php', 'content' => '<?php']));
        $this->assertSame('invalid_type', $this->error_code('fs_write', ['path' => 'wp-content/plugins/concierge-dev-test/x.phar', 'content' => 'x']));
        $this->assertSame('secret_file', $this->error_code('fs_write', ['path' => 'wp-content/plugins/concierge-dev-test/.env', 'content' => 'x']));
    }

    public function test_query_validation(): void
    {
        $refused = [
            'DELETE FROM wp_posts',
            'SELECT 1; DROP TABLE wp_posts',
            'SELECT * FROM wp_posts /* hi */',
            'SELECT SLEEP(10)',
            "SELECT * INTO OUTFILE '/tmp/x' FROM wp_users",
            'SELECT * FROM mysql.user',
            'WITH x AS (SELECT 1) UPDATE wp_posts SET post_title = 1',
            'SELECT * FROM wp_posts FOR UPDATE',
            'SET @a = 1',
            'SELECT user_pass AS h FROM wp_users',
            'SELECT `mysql`.`user`.* FROM `mysql`.`user`',
            "SELECT option_value AS v FROM wp_options WHERE option_name LIKE '%key%'",
            "SELECT HEX(option_value) FROM wp_options WHERE option_id = 1",
            "SELECT meta_value FROM wp_usermeta WHERE meta_key = 'session_tokens'",
        ];
        foreach ($refused as $sql) {
            $this->assertNotNull(Database::refusal($sql), $sql);
        }
        foreach (["SELECT * FROM wp_posts WHERE post_title = 'delete; drop -- me'", 'SHOW TABLES', 'DESCRIBE wp_posts', 'EXPLAIN SELECT 1', 'WITH x AS (SELECT 1) SELECT * FROM x'] as $sql) {
            $this->assertNull(Database::refusal($sql), $sql);
        }
        $this->assertSame('SELECT 1 LIMIT 11', Database::limited('SELECT 1', 10));
        $this->assertSame('SELECT 1 LIMIT 5', Database::limited('SELECT 1 LIMIT 5', 10));
        $this->assertSame('SELECT 1 LIMIT 11', Database::limited('SELECT 1 LIMIT 500', 10));
    }

    public function test_query_runs_read_only_and_masks_secrets(): void
    {
        global $wpdb;
        $result = $this->ok('db_query', ['sql' => "SELECT user_login FROM {$wpdb->users} ORDER BY ID LIMIT 1"]);
        $this->assertNotEmpty($result['rows'][0]['user_login']);
        $this->assertSame('query_refused', $this->error_code('db_query', ['sql' => "SELECT user_login, user_pass FROM {$wpdb->users}"]));
        $this->assertSame('[redacted]', Database::redact_row(['option_name' => 'stripe_secret_key', 'option_value' => 'sk_live'])['option_value']);
        update_option('payments_secret_key', 'sk_live_abcdefgh123');
        update_option('shop_settings', ['api_token' => 'tok_9876543210xyz']);
        $secrets = Database::secret_values();
        $this->assertSame('[redacted]', Database::redact_values(['v' => 'sk_live_abcdefgh123'], $secrets)['v'], 'aliased column');
        $this->assertSame('[redacted]', Database::redact_values(['v' => 'abcdefgh12'], $secrets)['v'], 'a piece of a secret');
        $this->assertSame('Hello world', Database::redact_values(['v' => 'Hello world'], $secrets)['v']);
        $this->assertSame('query_refused', $this->error_code('db_query', ['sql' => "UPDATE {$wpdb->options} SET option_value = 'x'"]));
        $schema = $this->ok('db_schema', ['table' => $wpdb->options]);
        $this->assertContains('option_name', array_column($schema['columns'], 'name'));
    }

    public function test_raw_options(): void
    {
        update_option('concierge_dev_probe', ['a' => 1]);
        $read = $this->ok('options_raw_get', ['name' => 'concierge_dev_probe']);
        $this->assertSame(['a' => 1], $read['options'][0]['value']);
        update_option('my_api_key', 'sekret');
        $this->assertSame('[redacted]', $this->ok('options_raw_get', ['name' => 'my_api_key'])['options'][0]['value']);

        $this->unlock();
        $this->assertSame('forbidden_option', $this->error_code('options_raw_update', ['name' => 'concierge_settings', 'value' => []]));
        $this->assertSame('forbidden_option', $this->error_code('options_raw_update', ['name' => 'siteurl', 'value' => 'https://x']));
        $this->assertSame('forbidden_option', $this->error_code('options_raw_update', ['name' => 'Concierge_Settings', 'value' => []]));
        $this->assertSame('forbidden_option', $this->error_code('options_raw_update', ['name' => 'Default_Role', 'value' => 'administrator']));
        $outcome = $this->call('options_raw_update', ['name' => 'my_plugin_setting', 'value' => ['on' => true]]);
        $this->assertSame(['on' => true], get_option('my_plugin_setting'));
        $this->ok('change_revert', ['log_id' => $outcome->log_id]);
        $this->assertFalse(get_option('my_plugin_setting'));
    }

    public function test_wpcli_refusals(): void
    {
        $this->assertSame(['post', 'list', '--format=json', 'a b'], Cli::split('wp post list --format=json "a b"'));
        foreach (['eval "echo 1;"', 'db query "DROP TABLE x"', 'config get DB_PASSWORD', 'plugin deactivate concierge', 'concierge token admin', 'option get x', 'user application-password create 1 x', 'post list --require=/tmp/x.php', '--debug eval "system(1);"', '--quiet shell', '@prod eval 1', 'post list @prod', 'option update siteurl x', 'search-replace a b', 'user create x x@x.org --role=administrator', 'cron event list --exec=x'] as $command) {
            $this->assertNotNull(Cli::refusal(Cli::split($command)), $command);
        }
        $this->assertNull(Cli::refusal(Cli::split('cron event list --format=json')));
        $this->assertNull(Cli::refusal(Cli::split('wp post list --post_type=page')));
    }

    public function test_php_eval_when_fully_unlocked(): void
    {
        $this->unlock(true);
        $result = $this->ok('php_eval', ['code' => 'echo "hi"; return get_bloginfo("name");']);
        $this->assertSame('hi', $result['output']);
        $this->assertStringContainsString(get_bloginfo('name'), $result['return']);
        $this->assertStringContainsString('DivisionByZeroError', (string) $this->ok('php_eval', ['code' => 'return 1 % 0;'])['error']);
    }
}

<?php

/**
 * Developer tools: files, database, debug log, raw options, WP-CLI, PHP.
 *
 * Off by default, administrators only, scope "developer". Reading works once the module is
 * on. Writing files, raw options and WP-CLI also need CONCIERGE_DEVELOPER in wp-config.php;
 * running PHP needs CONCIERGE_ALLOW_PHP_EVAL as well. Secrets are never read, file writes
 * are checked and undone if they break the site, database access is read-only.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Redactor;
use Concierge\Audit\Snapshot;
use Concierge\Developer\Cli;
use Concierge\Developer\Database;
use Concierge\Developer\DebugLog;
use Concierge\Developer\Files;
use Concierge\Developer\Unlock;

$admin = static fn (): bool => current_user_can('manage_options') && (!is_multisite() || is_super_admin());

/** Options an AI never changes, even here: they lock people out, grant roles or change Concierge's own rules. */
$locked_options = static function (string $name): bool {
    global $wpdb;
    $name = strtolower(trim($name));
    return str_starts_with($name, 'concierge')
        || in_array($name, ['siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role', 'active_plugins', 'template', 'stylesheet', strtolower($wpdb->prefix) . 'user_roles', 'auth_key', 'auth_salt', 'secure_auth_key', 'logged_in_key', 'nonce_key', 'recovery_keys'], true)
            || str_ends_with($name, 'user_roles');
};

$option_out = static function (string $name, mixed $value): mixed {
    if (Redactor::is_secret_key($name)) {
        return '[redacted]';
    }
    return Redactor::redact($value, 20000);
};

return [
    'fs-list' => [
        'label' => 'List files',
        'description' => 'Files and folders under a path of the WordPress install (relative to its root, e.g. "wp-content/themes/my-theme"), with sizes and dates. depth 1–3. Secret files (wp-config.php, .env, keys, backups, logs) are never shown.',
        'readonly' => true,
        'scope' => 'developer',
        'capability' => $admin,
        'input' => [
            'path' => ['type' => 'string', 'default' => 'wp-content'],
            'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3, 'default' => 1],
            'hidden' => ['type' => 'boolean', 'default' => false, 'description' => 'Include dotfiles.'],
        ],
        'execute' => static function (array $in): array|WP_Error {
            $root = Files::readable_path((string) $in['path']);
            if (is_wp_error($root)) {
                return $root;
            }
            if (!is_dir($root)) {
                return new WP_Error('not_a_folder', 'That is a file: read it with fs_read.', ['status' => 400]);
            }
            $items = [];
            $walk = static function (string $dir, int $level) use (&$walk, &$items, $in): void {
                $names = scandir($dir) ?: [];
                foreach ($names as $name) {
                    if ($name === '.' || $name === '..' || (!$in['hidden'] && str_starts_with($name, '.'))) {
                        continue;
                    }
                    $path = $dir . '/' . $name;
                    if (Files::hidden($path) || count($items) >= 1000) {
                        continue;
                    }
                    $is_dir = is_dir($path);
                    $items[] = ['path' => Files::display($path), 'type' => $is_dir ? 'dir' : 'file'] + ($is_dir ? [] : ['size' => (int) filesize($path), 'modified' => gmdate('c', (int) filemtime($path))]);
                    if ($is_dir && $level < (int) $in['depth'] && !is_link($path) && !in_array($name, ['node_modules', 'vendor'], true)) {
                        $walk($path, $level + 1);
                    }
                }
            };
            $walk($root, 1);
            return ['path' => Files::display($root), 'items' => $items, 'truncated' => count($items) >= 1000];
        },
    ],

    'fs-read' => [
        'label' => 'Read a file',
        'description' => 'Reads a text file of the WordPress install (path relative to its root), optionally a range of lines. Secret files are refused; binary files too.',
        'readonly' => true,
        'scope' => 'developer',
        'capability' => $admin,
        'input' => [
            'path' => ['type' => 'string', 'minLength' => 1],
            'offset' => ['type' => 'integer', 'minimum' => 1, 'default' => 1, 'description' => 'First line.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 1000, 'description' => 'How many lines.'],
        ],
        'required' => ['path'],
        'execute' => static function (array $in): array|WP_Error {
            $path = Files::readable_path((string) $in['path']);
            if (is_wp_error($path)) {
                return $path;
            }
            if (!is_file($path)) {
                return new WP_Error('not_a_file', 'That is a folder: list it with fs_list.', ['status' => 400]);
            }
            if (filesize($path) > Files::MAX_READ_BYTES * 8) {
                return new WP_Error('too_large', 'The file is too large to read here.', ['status' => 400]);
            }
            $content = (string) file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            if (Files::is_binary($content)) {
                return new WP_Error('binary', 'This is a binary file.', ['status' => 400]);
            }
            $lines = explode("\n", $content);
            $slice = array_slice($lines, (int) $in['offset'] - 1, (int) $in['limit']);
            $text = implode("\n", $slice);
            if (strlen($text) > Files::MAX_READ_BYTES) {
                $text = substr($text, 0, Files::MAX_READ_BYTES);
            }
            $to = (int) $in['offset'] + count($slice) - 1;
            return [
                'path' => Files::display($path),
                'lines_total' => count($lines),
                'from' => (int) $in['offset'],
                'to' => $to,
                'content' => $text,
                'more' => $to < count($lines) ? sprintf('Lines %d–%d of %d: read on with offset %d.', $in['offset'], $to, count($lines), $to + 1) : null,
            ];
        },
    ],

    'fs-search' => [
        'label' => 'Search in files',
        'description' => 'Finds text (or a regular expression) in the files under a path, like grep: returns file, line number and line. Skips secret files, binaries, node_modules and vendor unless the path is inside them.',
        'readonly' => true,
        'scope' => 'developer',
        'capability' => $admin,
        'input' => [
            'pattern' => ['type' => 'string', 'minLength' => 1],
            'path' => ['type' => 'string', 'default' => 'wp-content'],
            'regex' => ['type' => 'boolean', 'default' => false],
            'case_sensitive' => ['type' => 'boolean', 'default' => false],
            'extensions' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => ['php', 'js', 'css', 'json', 'html', 'twig', 'txt', 'md']],
            'max_results' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100],
        ],
        'required' => ['pattern'],
        'execute' => static function (array $in): array|WP_Error {
            $root = Files::readable_path((string) $in['path']);
            if (is_wp_error($root)) {
                return $root;
            }
            $flags = $in['case_sensitive'] ? '' : 'i';
            $regex = $in['regex'] ? '~' . str_replace('~', '\~', (string) $in['pattern']) . '~' . $flags . 'u' : '~' . preg_quote((string) $in['pattern'], '~') . '~' . $flags . 'u';
            if (@preg_match($regex, '') === false) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checking the pattern
                return new WP_Error('invalid_regex', 'The regular expression is not valid.', ['status' => 400]);
            }
            $extensions = array_map('strtolower', (array) $in['extensions']);
            $inside_skipped = (bool) preg_match('#/(node_modules|vendor)(/|$)#', $root);
            $results = [];
            $scanned = 0;
            $files = is_file($root) ? [new SplFileInfo($root)] : new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $f) => !($f->isDir() && (in_array($f->getFilename(), ['.git', '.svn'], true) || (!$inside_skipped && in_array($f->getFilename(), ['node_modules', 'vendor'], true))))
            ));
            foreach ($files as $file) {
                if (!$file->isFile() || !in_array(strtolower($file->getExtension()), $extensions, true) || $file->getSize() > 2 * 1024 * 1024 || Files::hidden($file->getPathname())) {
                    continue;
                }
                if (++$scanned > 20000) {
                    break;
                }
                $handle = fopen($file->getPathname(), 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                if ($handle === false) {
                    continue;
                }
                $n = 0;
                while (($line = fgets($handle)) !== false) {
                    $n++;
                    if (preg_match($regex, $line)) {
                        $results[] = ['file' => Files::display($file->getPathname()), 'line' => $n, 'text' => mb_substr(rtrim($line), 0, 300)];
                        if (count($results) >= (int) $in['max_results']) {
                            break 2;
                        }
                    }
                }
                fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            }
            return ['matches' => $results, 'files_scanned' => $scanned, 'truncated' => count($results) >= (int) $in['max_results']];
        },
    ],

    'fs-write' => [
        'label' => 'Write a file',
        'description' => 'Creates or replaces a file in a plugin, theme or mu-plugins folder. PHP is syntax-checked before saving; when the file is loaded on every page (active plugin or theme, mu-plugin) the site is checked after saving and the change is undone if it broke. The previous version is kept for change_revert. Needs CONCIERGE_DEVELOPER in wp-config.php. Prefer fs_edit for small changes.',
        'scope' => 'developer',
        'destructive' => true,
        'capability' => $admin,
        'input' => [
            'path' => ['type' => 'string', 'minLength' => 1, 'description' => 'Relative to the WordPress root, e.g. wp-content/themes/my-child/functions.php'],
            'content' => ['type' => 'string'],
        ],
        'required' => ['path', 'content'],
        'execute' => static function (array $in): array|WP_Error {
            $locked = Unlock::require_developer();
            if ($locked) {
                return $locked;
            }
            $path = Files::writable_path((string) $in['path']);
            if (is_wp_error($path)) {
                return $path;
            }
            return Files::write($path, (string) $in['content'], 'Wrote ' . Files::display($path));
        },
    ],

    'fs-edit' => [
        'label' => 'Edit a file',
        'description' => 'Replaces exact text in a plugin, theme or mu-plugin file: each edit\'s find must appear exactly once (or set all: true). All edits apply together or none do; then the same checks as fs_write (syntax, site health, automatic rollback, undo). Needs CONCIERGE_DEVELOPER.',
        'scope' => 'developer',
        'destructive' => true,
        'capability' => $admin,
        'input' => [
            'path' => ['type' => 'string', 'minLength' => 1],
            'edits' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'properties' => [
                'find' => ['type' => 'string', 'minLength' => 1],
                'replace' => ['type' => 'string'],
                'all' => ['type' => 'boolean', 'default' => false],
            ], 'required' => ['find', 'replace']]],
        ],
        'required' => ['path', 'edits'],
        'execute' => static function (array $in): array|WP_Error {
            $locked = Unlock::require_developer();
            if ($locked) {
                return $locked;
            }
            $path = Files::writable_path((string) $in['path']);
            if (is_wp_error($path)) {
                return $path;
            }
            if (!is_file($path)) {
                return new WP_Error('not_found', 'The file does not exist: create it with fs_write.', ['status' => 404]);
            }
            $content = (string) file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            foreach ($in['edits'] as $i => $edit) {
                $count = substr_count($content, (string) $edit['find']);
                if ($count === 0) {
                    return new WP_Error('not_found', sprintf('Edit %d: the text to find is not in the file (it must match exactly, spaces and line breaks included).', $i + 1), ['status' => 400]);
                }
                if ($count > 1 && empty($edit['all'])) {
                    return new WP_Error('ambiguous', sprintf('Edit %d: the text appears %d times. Include more surrounding text, or set all: true.', $i + 1, $count), ['status' => 400]);
                }
                $content = str_replace((string) $edit['find'], (string) $edit['replace'], $content);
            }
            return Files::write($path, $content, sprintf('Edited %s (%d change%s)', Files::display($path), count($in['edits']), count($in['edits']) > 1 ? 's' : ''));
        },
    ],

    'debug-log-read' => [
        'label' => 'Read the debug log',
        'description' => 'The last entries of the PHP/WordPress debug log, newest last, filtered by level (fatal, warning, notice, deprecated, database) or text. Passwords, tokens and keys are masked. Also says whether WP_DEBUG and WP_DEBUG_LOG are on.',
        'readonly' => true,
        'scope' => 'developer',
        'capability' => $admin,
        'input' => [
            'entries' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 50],
            'level' => ['type' => 'string', 'enum' => ['all', 'fatal', 'warning', 'notice', 'deprecated', 'database'], 'default' => 'all'],
            'search' => ['type' => 'string', 'default' => ''],
        ],
        'execute' => static fn (array $in): array => DebugLog::tail((int) $in['entries'], (string) $in['level'], (string) $in['search']),
    ],

    'db-schema' => [
        'label' => 'Database tables',
        'description' => 'This site\'s database tables with rows and size; with table, its columns and indexes. The table prefix is ' . ($GLOBALS['wpdb']->prefix ?? 'wp_') . '.',
        'readonly' => true,
        'scope' => 'developer',
        'capability' => $admin,
        'input' => ['table' => ['type' => 'string']],
        'execute' => static function (array $in): array|WP_Error {
            global $wpdb;
            if (!empty($in['table'])) {
                return Database::table((string) $in['table']);
            }
            return ['prefix' => $wpdb->prefix, 'tables' => Database::tables()];
        },
    ],

    'db-query' => [
        'label' => 'Query the database',
        'description' => 'Runs one read-only query: SELECT, SHOW, DESCRIBE, EXPLAIN or WITH … SELECT. No writes, comments or multiple statements; at most 500 rows (a LIMIT is added) and 5 seconds. Password hashes, keys, tokens and secret options are masked. Use the real table names (see db_schema for the prefix).',
        'readonly' => true,
        'scope' => 'developer',
        'capability' => $admin,
        'input' => [
            'sql' => ['type' => 'string', 'minLength' => 1],
            'max_rows' => ['type' => 'integer', 'minimum' => 1, 'maximum' => Database::MAX_ROWS, 'default' => 200],
        ],
        'required' => ['sql'],
        'execute' => static fn (array $in): array|WP_Error => Database::query((string) $in['sql'], (int) $in['max_rows']),
    ],

    'options-raw-get' => [
        'label' => 'Read raw options',
        'description' => 'Any option by name, or many with a pattern (SQL LIKE, e.g. "woocommerce_%"), with its stored value (arrays and objects decoded), size and autoload. Secret options are masked. For the usual site settings prefer settings_get.',
        'readonly' => true,
        'scope' => 'developer',
        'capability' => $admin,
        'input' => [
            'name' => ['type' => 'string'],
            'like' => ['type' => 'string'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
        ],
        'execute' => static function (array $in) use ($option_out): array|WP_Error {
            global $wpdb;
            if (!empty($in['name'])) {
                $row = $wpdb->get_row($wpdb->prepare("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $in['name']), ARRAY_A);
                if (!$row) {
                    return new WP_Error('not_found', sprintf('No option "%s".', $in['name']), ['status' => 404]);
                }
                $rows = [$row];
            } elseif (!empty($in['like'])) {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d", $in['like'], $in['limit']), ARRAY_A) ?: [];
            } else {
                return new WP_Error('invalid_arguments', 'Give name or like.', ['status' => 400]);
            }
            return ['options' => array_map(static fn ($r) => [
                'name' => $r['option_name'],
                'value' => $option_out($r['option_name'], maybe_unserialize($r['option_value'])),
                'bytes' => strlen((string) $r['option_value']),
                'autoload' => $r['autoload'],
            ], $rows)];
        },
    ],

    'options-raw-update' => [
        'label' => 'Change a raw option',
        'description' => 'Sets (or deletes) any option, with the value as JSON (arrays and objects are stored as WordPress stores them). Undoable with change_revert. Never: site address, admin email, registration and default role, active plugins and theme, roles, or Concierge\'s own settings (use the dedicated tools). Needs CONCIERGE_DEVELOPER.',
        'scope' => 'developer',
        'destructive' => true,
        'capability' => $admin,
        'input' => [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
            'value' => ['type' => ['string', 'number', 'integer', 'boolean', 'array', 'object', 'null'], 'description' => 'Any JSON value. Omit with delete: true.'],
            'delete' => ['type' => 'boolean', 'default' => false],
            'autoload' => ['type' => 'boolean'],
        ],
        'required' => ['name'],
        'execute' => static function (array $in) use ($locked_options): array|WP_Error {
            $locked = Unlock::require_developer();
            if ($locked) {
                return $locked;
            }
            $name = (string) $in['name'];
            if ($locked_options($name)) {
                return new WP_Error('forbidden_option', sprintf('"%s" is never changed by AI here.', $name), ['status' => 403]);
            }
            if (!$in['delete'] && !array_key_exists('value', $in)) {
                return new WP_Error('invalid_arguments', 'Send value, or delete: true.', ['status' => 400]);
            }
            $before = Snapshot::option($name);
            if ($in['delete']) {
                delete_option($name);
            } else {
                update_option($name, $in['value'], isset($in['autoload']) ? (bool) $in['autoload'] : null);
            }
            ChangeSet::record('option', $name, $before, Snapshot::option($name), ($in['delete'] ? 'Deleted option ' : 'Changed option ') . $name);
            return ['name' => $name, 'deleted' => (bool) $in['delete'], 'exists' => get_option($name, null) !== null];
        },
    ],

    'wpcli-run' => [
        'label' => 'Run a WP-CLI command',
        'description' => 'Runs one WP-CLI command as you, with a 60-second limit, from an allowlist of diagnostics, lists and housekeeping: ' . implode(', ', Cli::allowed()) . '. Parameters go after the command (e.g. "post list --post_type=page --format=json"). Changes made here are not in the undo history. Needs CONCIERGE_DEVELOPER and WP-CLI on the server.',
        'scope' => 'developer',
        'destructive' => true,
        'open_world' => true,
        'capability' => $admin,
        'input' => ['command' => ['type' => 'string', 'minLength' => 1, 'description' => 'Without the leading "wp".']],
        'required' => ['command'],
        'execute' => static function (array $in): array|WP_Error {
            $locked = Unlock::require_developer();
            return $locked ?? Cli::run((string) $in['command']);
        },
    ],

    'php-eval' => [
        'label' => 'Run PHP',
        'description' => 'Runs PHP code inside WordPress (without the opening <?php) and returns what it printed, what it returned and any errors. Not undoable: for development copies of a site. Needs CONCIERGE_DEVELOPER and CONCIERGE_ALLOW_PHP_EVAL in wp-config.php.',
        'scope' => 'developer',
        'destructive' => true,
        'open_world' => true,
        'capability' => $admin,
        'input' => ['code' => ['type' => 'string', 'minLength' => 1]],
        'required' => ['code'],
        'execute' => static function (array $in): array|WP_Error {
            $locked = Unlock::require_php_eval();
            if ($locked) {
                return $locked;
            }
            $code = preg_replace('/^\s*<\?php\s*/', '', (string) $in['code']);
            $notices = [];
            set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$notices): bool { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
                $notices[] = sprintf('%s on line %d', $message, $line);
                return true;
            });
            $level = ob_get_level();
            ob_start();
            $result = null;
            $error = null;
            try {
                $result = eval($code); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the purpose of this tool, behind two wp-config switches
            } catch (Throwable $e) {
                $error = get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ')';
            }
            $output = '';
            while (ob_get_level() > $level) {
                $output = (string) ob_get_clean() . $output;
            }
            restore_error_handler();
            $exported = var_export(Redactor::redact($result, 20000), true); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
            return [
                'output' => mb_substr($output, 0, 100000),
                'return' => mb_substr($exported, 0, 50000),
                'error' => $error,
                'notices' => array_slice($notices, 0, 50),
            ];
        },
    ],
];

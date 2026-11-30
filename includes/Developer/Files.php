<?php

/**
 * Files for the developer tools: which paths can be read or written, reading safely, and
 * writing with a backup, a syntax check and a health check that undoes a write that breaks
 * the site.
 *
 * Reading covers the WordPress install and wp-content, minus secrets (wp-config.php, .env,
 * keys, database dumps, backups, logs, version control). Writing covers plugins, themes and
 * must-use plugins only, never Concierge itself, and needs CONCIERGE_DEVELOPER.
 */

declare(strict_types=1);

namespace Concierge\Developer;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Handlers;
use Concierge\Safety\SafeActivation;
use WP_Error;

final class Files
{
    public const MAX_READ_BYTES = 512 * 1024;
    public const MAX_WRITE_BYTES = 1024 * 1024;
    private const WRITABLE_EXTENSIONS = ['php', 'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'css', 'scss', 'json', 'html', 'htm', 'txt', 'md', 'svg', 'twig', 'xml', 'yml', 'yaml', 'po', 'pot'];

    public static function boot(): void
    {
        Handlers::extend('file', static function (string $path): ?array {
            return is_file($path) ? ['sha1' => (string) sha1_file($path), 'content' => (string) file_get_contents($path)] : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        }, static function (string $path, mixed $before): bool|WP_Error {
            if (!current_user_can('manage_options') || !Unlock::developer()) {
                return new WP_Error('forbidden', 'Restoring files needs an administrator and CONCIERGE_DEVELOPER.');
            }
            $checked = self::writable_path($path);
            if (is_wp_error($checked)) {
                return $checked;
            }
            if ($before === null) {
                return is_file($checked) && !wp_delete_file_from_directory($checked, dirname($checked)) ? new WP_Error('delete_failed', 'The file could not be removed.') : true;
            }
            return self::put($checked, (string) ($before['content'] ?? '')) ? true : new WP_Error('write_failed', 'The file could not be written.');
        });
    }

    /** @return list<string> real paths that may be read */
    private static function read_roots(): array
    {
        return array_values(array_unique(array_filter([realpath(ABSPATH), realpath(WP_CONTENT_DIR)])));
    }

    /** @return list<string> real paths that may be written */
    public static function write_roots(): array
    {
        return array_values(array_unique(array_filter([realpath(WP_PLUGIN_DIR), realpath(get_theme_root()), realpath(WPMU_PLUGIN_DIR)])));
    }

    /** A path as the AI gives it (relative to the WordPress root, or absolute) → absolute. */
    public static function absolute(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || $path === '.' || $path === '/') {
            return rtrim(ABSPATH, '/');
        }
        if (str_starts_with($path, '/') && (str_starts_with($path, rtrim(ABSPATH, '/')) || str_starts_with($path, WP_CONTENT_DIR) || is_dir(dirname($path)))) {
            return $path;
        }
        return rtrim(ABSPATH, '/') . '/' . ltrim($path, '/');
    }

    /** The path shown to the AI: relative to the WordPress root when inside it. */
    public static function display(string $absolute): string
    {
        $root = rtrim((string) realpath(ABSPATH), '/') . '/';
        return str_starts_with($absolute, $root) ? substr($absolute, strlen($root)) : $absolute;
    }

    /** Whether a path points at something secret (never read, listed or written). */
    public static function is_secret(string $path): bool
    {
        $name = strtolower(basename($path));
        if (in_array($name, ['wp-config.php', '.htpasswd', 'auth.json', '.npmrc', '.pgpass', '.my.cnf', 'debug.log', 'error_log', '.user.ini', 'php.ini'], true)) {
            return true;
        }
        if (preg_match('/^wp-config|^local-config\.php|^(db|database|secrets?|credentials?)[._-].*\.(php|json|ini|ya?ml)$|[~#]$|\.(save|swo|dist\.php)$|^\.env(\..*)?$|^id_(rsa|dsa|ecdsa|ed25519)|\.(pem|key|crt|p12|pfx|sql|sqlite|sqlite3|db|bak|old|orig|swp|log|zip|tar|tgz|gz|bz2|7z|rar|wpress|jpa|daf)$/', $name)) {
            return true;
        }
        foreach (explode('/', strtolower(str_replace('\\', '/', $path))) as $segment) {
            if (preg_match('/^(\.git|\.svn|\.hg|\.ssh|backups?|updraft|ai1wm-backups|wpvividbackups|backwpup.*|wp-snapshots|backup-db|uploads\/wc-logs|wc-logs)$/', $segment)) {
                return true;
            }
        }
        /** Whether a file is off-limits to the developer tools. */
        return (bool) apply_filters('concierge_secret_file', false, $path);
    }

    /** Hidden from listings and searches: secret by its own name or by what a link points to. */
    public static function hidden(string $path): bool
    {
        if (self::is_secret($path)) {
            return true;
        }
        $real = realpath($path);
        return $real !== false && ($real !== $path && (self::is_secret($real) || !self::inside($real, self::read_roots())));
    }

    private static function inside(string $real, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($real === $root || str_starts_with($real, rtrim($root, '/') . '/')) {
                return true;
            }
        }
        return false;
    }

    /** An existing path that may be read, resolved (symlinks included) → real path. */
    public static function readable_path(string $path): string|WP_Error
    {
        // Secret names are refused before anything else: whether they exist is not told either.
        if (self::is_secret($path)) {
            return new WP_Error('secret_file', 'That file may hold secrets (configuration, keys, backups, logs) and is never read. For the debug log use debug_log_read.', ['status' => 403]);
        }
        $real = realpath(self::absolute($path));
        if ($real === false) {
            return new WP_Error('not_found', sprintf('"%s" does not exist.', $path), ['status' => 404]);
        }
        if (!self::inside($real, self::read_roots())) {
            return new WP_Error('outside_root', 'Only files of this WordPress install can be read.', ['status' => 403]);
        }
        if (self::is_secret($real) || self::is_secret(self::display($real))) {
            return new WP_Error('secret_file', sprintf('"%s" may hold secrets (configuration, keys, backups, logs) and is never read. For the debug log use debug_log_read.', self::display($real)), ['status' => 403]);
        }
        return $real;
    }

    /** A path that may be written (it may not exist yet; its folder must) → absolute path. */
    public static function writable_path(string $path): string|WP_Error
    {
        $absolute = self::absolute($path);
        $dir = realpath(dirname($absolute));
        if ($dir === false) {
            return new WP_Error('not_found', sprintf('The folder of "%s" does not exist.', $path), ['status' => 404]);
        }
        $target = $dir . '/' . basename($absolute);
        $real = file_exists($target) ? (string) realpath($target) : $target;
        $own = realpath(CONCIERGE_DIR);
        if ($own !== false && self::inside($real, [$own])) {
            return new WP_Error('forbidden', 'Concierge does not let AI change Concierge itself.', ['status' => 403]);
        }
        if (!self::inside($real, self::write_roots())) {
            return new WP_Error('outside_root', 'Files can only be written in plugins, themes and must-use plugins.', ['status' => 403]);
        }
        if (self::is_secret($real)) {
            return new WP_Error('secret_file', 'That kind of file is never written.', ['status' => 403]);
        }
        $extension = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (!in_array($extension, self::WRITABLE_EXTENSIONS, true)) {
            return new WP_Error('invalid_type', sprintf('Only code and text files can be written (%s).', implode(', ', self::WRITABLE_EXTENSIONS)), ['status' => 400]);
        }
        return $real;
    }

    public static function is_binary(string $content): bool
    {
        return str_contains(substr($content, 0, 8192), "\0");
    }

    /** PHP syntax errors, found without running the code. */
    public static function lint(string $path, string $content): ?string
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json' && $content !== '' && json_decode($content) === null && json_last_error() !== JSON_ERROR_NONE) {
                return 'Invalid JSON: ' . json_last_error_msg();
            }
            return null;
        }
        try {
            \PhpToken::tokenize($content, TOKEN_PARSE);
        } catch (\ParseError $e) {
            return sprintf('PHP syntax error on line %d: %s', $e->getLine(), $e->getMessage());
        }
        return null;
    }

    private static function put(string $path, string $content): bool
    {
        $written = file_put_contents($path, $content, LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
        return $written !== false;
    }

    /** Whether WordPress loads this file on every request (active plugin or theme, mu-plugin). */
    public static function is_live(string $path): bool
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
            return false;
        }
        $mu = realpath(WPMU_PLUGIN_DIR);
        if ($mu !== false && self::inside($path, [$mu])) {
            return true;
        }
        foreach ([get_stylesheet_directory(), get_template_directory()] as $theme) {
            $theme = realpath($theme);
            if ($theme !== false && self::inside($path, [$theme])) {
                return true;
            }
        }
        $plugins = realpath(WP_PLUGIN_DIR);
        if ($plugins !== false && self::inside($path, [$plugins])) {
            $relative = substr($path, strlen($plugins) + 1);
            $folder = explode('/', $relative)[0];
            foreach ((array) get_option('active_plugins', []) as $active) {
                if ($active === $relative || explode('/', (string) $active)[0] === $folder) {
                    return true;
                }
            }
            foreach (array_keys((array) get_site_option('active_sitewide_plugins', [])) as $active) {
                if (explode('/', (string) $active)[0] === $folder) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Writes a file: backup in the undo history, syntax check before, health check after
     * (with automatic rollback when the site breaks).
     *
     * @return array<string,mixed>|WP_Error
     */
    public static function write(string $path, string $content, string $summary): array|WP_Error
    {
        if (strlen($content) > self::MAX_WRITE_BYTES) {
            return new WP_Error('too_large', sprintf('Files up to %d KB can be written.', self::MAX_WRITE_BYTES / 1024), ['status' => 400]);
        }
        $lint = self::lint($path, $content);
        if ($lint !== null) {
            return new WP_Error('syntax_error', $lint . ' Nothing was written.', ['status' => 400]);
        }
        $existed = is_file($path);
        $before = $existed ? ['sha1' => (string) sha1_file($path), 'content' => (string) file_get_contents($path)] : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ($before !== null && strlen($before['content']) > self::MAX_WRITE_BYTES) {
            return new WP_Error('too_large', 'The current file is too large to back up, so it is not changed.', ['status' => 400]);
        }
        if (!is_writable($existed ? $path : dirname($path))) {
            return new WP_Error('not_writable', 'The web server cannot write there (file permissions).', ['status' => 403]);
        }
        if (!self::put($path, $content)) {
            return new WP_Error('write_failed', 'The file could not be written.');
        }
        $health = ['healthy' => null, 'checked' => []];
        if (self::is_live($path)) {
            $health = SafeActivation::check();
            if ($health['healthy'] === false) {
                if ($before === null) {
                    wp_delete_file($path);
                } else {
                    self::put($path, $before['content']);
                }
                return new WP_Error('broke_site', sprintf('The change broke the site, so it was undone. %s', $health['problem'] ?? ''), ['status' => 409]);
            }
        }
        ChangeSet::record('file', $path, $before, ['sha1' => sha1($content), 'content' => $content], $summary);
        return [
            'path' => self::display($path),
            'created' => !$existed,
            'bytes' => strlen($content),
            'lines' => substr_count($content, "\n") + 1,
            'site_check' => match ($health['healthy']) {
                true => 'The site still loads.',
                false => 'broken',
                default => self::is_live($path) ? 'Could not verify: ' . ($health['problem'] ?? 'the site cannot call itself.') : 'Not loaded on every page (inactive plugin or not PHP): not checked.',
            },
        ];
    }
}

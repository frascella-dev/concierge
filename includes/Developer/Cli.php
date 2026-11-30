<?php

/**
 * WP-CLI for the developer tools: a command run as the connected user, without a shell
 * (arguments go straight to the process), with a time limit and a list of commands that are
 * never run (code execution, the database, wp-config, Concierge itself).
 */

declare(strict_types=1);

namespace Concierge\Developer;

use WP_Error;

final class Cli
{
    public const TIMEOUT = 60;
    private const MAX_OUTPUT = 100 * 1024;

    /** Command prefixes that are refused: they run code, change credentials or bypass the rules. */
    private const DENIED = [
        'eval', 'eval-file', 'shell', 'db', 'config', 'package', 'cli', 'server', 'concierge',
        'core download', 'core install', 'core multisite-install', 'core multisite-convert', 'core update-db',
        'site empty', 'site delete', 'user application-password', 'user session', 'user reset-password',
        'plugin install', 'plugin delete', 'plugin uninstall', 'theme install', 'theme delete',
    ];

    /** Global parameters that are refused: they load code or reach other servers. */
    private const DENIED_FLAGS = ['--exec', '--require', '--path', '--ssh', '--http', '--user', '--skip-plugins', '--skip-themes', '--context'];

    /** The wp-cli binary, as a command array prefix, or null when it cannot run here. */
    public static function binary(): ?array
    {
        if (!function_exists('proc_open') || in_array('proc_open', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
            return null;
        }
        /** The path to wp-cli (a binary or wp-cli.phar). */
        $path = (string) apply_filters('concierge_wpcli_path', defined('CONCIERGE_WPCLI') ? (string) CONCIERGE_WPCLI : '');
        if ($path === '') {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin') as $dir) {
                foreach (['wp', 'wp-cli.phar', 'wp-cli'] as $name) {
                    if (is_file($dir . '/' . $name) && is_executable($dir . '/' . $name)) {
                        $path = $dir . '/' . $name;
                        break 2;
                    }
                }
            }
        }
        if ($path === '' || !is_file($path)) {
            return null;
        }
        if (str_ends_with($path, '.phar')) {
            $php = PHP_BINDIR . '/php';
            return is_executable($php) ? [$php, $path] : null;
        }
        return [$path];
    }

    /**
     * Splits a command line into arguments (quotes respected), without a shell.
     *
     * @return list<string>
     */
    public static function split(string $command): array
    {
        $args = [];
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\'|(\S+)/', $command, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            if (isset($m[3]) && $m[3] !== '') {
                $args[] = $m[3];
            } elseif (isset($m[2]) && $m[2] !== '') {
                $args[] = $m[2];
            } else {
                $args[] = stripcslashes($m[1]);
            }
        }
        if (($args[0] ?? '') === 'wp') {
            array_shift($args);
        }
        return $args;
    }

    /** @param list<string> $args */
    public static function refusal(array $args): ?string
    {
        if ($args === []) {
            return 'No command.';
        }
        $words = [];
        foreach ($args as $arg) {
            if (str_starts_with($arg, '-')) {
                break;
            }
            $words[] = strtolower($arg);
        }
        $line = implode(' ', $words);
        foreach (self::DENIED as $denied) {
            if ($line === $denied || str_starts_with($line, $denied . ' ')) {
                return sprintf('"wp %s" is not run by Concierge (it can run code, reach the database directly, change credentials or Concierge itself).', $denied);
            }
        }
        foreach ($args as $arg) {
            foreach (self::DENIED_FLAGS as $flag) {
                if ($arg === $flag || str_starts_with($arg, $flag . '=')) {
                    return sprintf('The %s parameter is not allowed.', $flag);
                }
            }
        }
        if ($words !== [] && in_array($words[0], ['plugin', 'theme'], true) && preg_grep('/^concierge(\/|$)/i', $args)) {
            return 'Concierge does not let AI change Concierge itself.';
        }
        return null;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function run(string $command): array|WP_Error
    {
        $binary = self::binary();
        if ($binary === null) {
            return new WP_Error('wpcli_unavailable', 'WP-CLI cannot run here: it is not installed where PHP can find it, or this host disables proc_open. Set CONCIERGE_WPCLI in wp-config.php to its path.', ['status' => 501]);
        }
        $args = self::split($command);
        $refusal = self::refusal($args);
        if ($refusal !== null) {
            return new WP_Error('command_refused', $refusal, ['status' => 403]);
        }
        $user = wp_get_current_user();
        $cmd = array_merge($binary, $args, ['--path=' . rtrim(ABSPATH, '/'), '--user=' . $user->ID, '--no-color']);
        if (is_multisite()) {
            $cmd[] = '--url=' . home_url('/');
        }
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ABSPATH, ['PATH' => (string) getenv('PATH'), 'HOME' => (string) (getenv('HOME') ?: sys_get_temp_dir()), 'WP_CLI_CACHE_DIR' => get_temp_dir() . 'wp-cli-cache']);
        if (!is_resource($process)) {
            return new WP_Error('wpcli_failed', 'WP-CLI could not be started.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $started = time();
        $timed_out = false;
        $exit = null;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            if (stream_select($read, $write, $except, 1) === false) {
                break;
            }
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit = (int) $status['exitcode'];
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
                break;
            }
            if (time() - $started > self::TIMEOUT) {
                proc_terminate($process, 9);
                $timed_out = true;
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return [
            'command' => 'wp ' . implode(' ', $args),
            'exit_code' => $timed_out ? null : ($exit ?? $code),
            'output' => self::clip(DebugLog::redact($out)),
            'errors' => self::clip(DebugLog::redact($err)),
            'timed_out' => $timed_out ? sprintf('Stopped after %d seconds.', self::TIMEOUT) : null,
        ];
    }

    private static function clip(string $text): string
    {
        return strlen($text) > self::MAX_OUTPUT ? substr($text, 0, self::MAX_OUTPUT) . "\n… [cut: " . strlen($text) . ' bytes]' : $text;
    }
}

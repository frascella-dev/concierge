<?php

/**
 * The PHP/WordPress debug log: where it is, its last entries (grouped, filtered), with
 * passwords, tokens and keys masked.
 */

declare(strict_types=1);

namespace Concierge\Developer;

final class DebugLog
{
    public static function path(): ?string
    {
        $path = null;
        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            $path = is_string(WP_DEBUG_LOG) && !in_array(strtolower(WP_DEBUG_LOG), ['1', 'true'], true) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
        }
        $ini = (string) ini_get('error_log');
        if (($path === null || !is_readable($path)) && $ini !== '' && !in_array($ini, ['syslog', '/dev/stderr', '/dev/stdout'], true)) {
            $path = $ini;
        }
        return $path !== null && is_readable($path) ? $path : null;
    }

    public static function redact(string $text): string
    {
        return (string) preg_replace(
            [
                '/(pass(?:word|wd)?|secret|token|api[_-]?key|auth|key|salt|nonce)(["\']?\s*[=:]>?\s*["\']?)([^\s"\'&,;]{3,})/i',
                '/Bearer\s+[A-Za-z0-9._~+\/=-]+/i',
                '/cnc_(?:at|rt|pat)_[A-Za-z0-9_-]+/',
                '/Basic\s+[A-Za-z0-9+\/=]{8,}/i',
            ],
            ['$1$2[redacted]', 'Bearer [redacted]', 'cnc_[redacted]', 'Basic [redacted]'],
            $text
        );
    }

    /**
     * The last entries, newest last.
     *
     * @return array<string,mixed>
     */
    public static function tail(int $entries = 50, string $level = 'all', string $search = ''): array
    {
        $path = self::path();
        $state = [
            'wp_debug' => defined('WP_DEBUG') && WP_DEBUG,
            'wp_debug_log' => defined('WP_DEBUG_LOG') ? WP_DEBUG_LOG : false,
            'wp_debug_display' => defined('WP_DEBUG_DISPLAY') ? WP_DEBUG_DISPLAY : true,
        ];
        if ($path === null) {
            return $state + ['file' => null, 'entries' => [], 'note' => "No readable debug log. Logging needs define( 'WP_DEBUG', true ); and define( 'WP_DEBUG_LOG', true ); in wp-config.php."];
        }
        $size = (int) filesize($path);
        $handle = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ($handle === false) {
            return $state + ['file' => Files::display($path), 'entries' => [], 'note' => 'The log could not be opened.'];
        }
        $chunk = min($size, 512 * 1024);
        fseek($handle, -$chunk, SEEK_END);
        $data = (string) fread($handle, $chunk); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        // Entries start with "[30-Nov-2026 10:00:00 UTC]"; stack traces continue them.
        $parts = preg_split('/\n(?=\[\d{2}-[A-Za-z]{3}-\d{4} )/', $data) ?: [];
        if ($chunk < $size) {
            array_shift($parts); // Probably cut in the middle.
        }
        $patterns = [
            'fatal' => '/PHP (Fatal|Parse) error|Uncaught/',
            'warning' => '/PHP Warning/',
            'notice' => '/PHP Notice/',
            'deprecated' => '/PHP Deprecated|is <strong>deprecated<\/strong>|Deprecated:/',
            'database' => '/WordPress database error/',
        ];
        $out = [];
        foreach (array_reverse($parts) as $part) {
            $part = trim($part);
            if ($part === '' || ($level !== 'all' && isset($patterns[$level]) && !preg_match($patterns[$level], $part)) || ($search !== '' && stripos($part, $search) === false)) {
                continue;
            }
            $out[] = self::redact(mb_substr($part, 0, 4000));
            if (count($out) >= $entries) {
                break;
            }
        }
        return $state + [
            'file' => Files::display($path),
            'size_kb' => (int) round($size / 1024),
            'modified' => gmdate('c', (int) filemtime($path)),
            'entries' => array_reverse($out),
        ];
    }
}

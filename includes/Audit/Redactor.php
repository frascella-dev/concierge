<?php

/**
 * Keeps secrets out of what Concierge shows or stores: option values, meta, log arguments.
 */

declare(strict_types=1);

namespace Concierge\Audit;

final class Redactor
{
    public const MASK = '[redacted]';

    /** Key names that hold secrets, whatever plugin they belong to. */
    public static function is_secret_key(string $key): bool
    {
        $key = strtolower($key);
        static $exact = null;
        if ($exact === null) {
            $exact = [
                'user_pass', 'user_activation_key', 'session_tokens', '_application_passwords',
                'auth_key', 'secure_auth_key', 'logged_in_key', 'nonce_key', 'auth_salt',
                'secure_auth_salt', 'logged_in_salt', 'nonce_salt', 'recovery_keys', 'cron',
                'wp_user_roles', 'mailserver_pass', 'db_password',
            ];
        }
        if (in_array($key, $exact, true)) {
            return true;
        }
        /** Extra key patterns (regular expressions) whose values are never shown. */
        $patterns = apply_filters('concierge_redacted_keys', [
            '/pass(word|wd)?($|_)/', '/secret/', '/(^|_)token(s)?($|_)/', '/api_?key/', '/(^|_)key$/',
            '/private/', '/credential/', '/(^|_)salt$/', '/license/', '/smtp_pass/', '/webhook_?secret/',
            '/client_?secret/', '/access_?key/', '/signature/', '/(^|_)otp($|_)/','/2fa|two_factor|totp/',
        ]);
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $key)) {
                return true;
            }
        }
        return false;
    }

    /** Masks secret keys in nested data, and shortens long strings when $max_string > 0. */
    public static function redact(mixed $value, int $max_string = 0, int $depth = 0): mixed
    {
        if ($depth > 12) {
            return '…';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = is_string($k) && self::is_secret_key($k) ? self::MASK : self::redact($v, $max_string, $depth + 1);
            }
            return $out;
        }
        if (is_object($value)) {
            return self::redact(get_object_vars($value), $max_string, $depth + 1);
        }
        if (is_string($value) && $max_string > 0 && mb_strlen($value) > $max_string) {
            return mb_substr($value, 0, $max_string) . '… (' . mb_strlen($value) . ' chars)';
        }
        return $value;
    }
}

<?php

/**
 * Who may connect an AI at all, and from where.
 */

declare(strict_types=1);

namespace Concierge\Policy;

use Concierge\Settings;

final class Access
{
    public static function user_can_connect(int $user_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }
        if (is_multisite() && is_super_admin($user_id)) {
            return true;
        }
        $user = get_userdata($user_id);
        if (!$user) {
            return false;
        }
        $allowed = (array) Settings::get('roles');
        return (bool) array_intersect($allowed, (array) $user->roles) || user_can($user, 'concierge_connect');
    }

    /** Whether the client's IP may call at all (when an allowlist is set). */
    public static function ip_allowed(string $ip): bool
    {
        $list = (array) Settings::get('ip_allowlist');
        if ($list === []) {
            return true;
        }
        foreach ($list as $entry) {
            if (self::ip_in($ip, (string) $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function ip_in(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        if (!filter_var($ip, FILTER_VALIDATE_IP) || !filter_var($subnet, FILTER_VALIDATE_IP)) {
            return false;
        }
        $ip_bin = inet_pton($ip);
        $net_bin = inet_pton((string) $subnet);
        if ($ip_bin === false || $net_bin === false || strlen($ip_bin) !== strlen($net_bin)) {
            return false;
        }
        if ($bits === null) {
            return $ip_bin === $net_bin;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($ip_bin, 0, $bytes) !== substr($net_bin, 0, $bytes)) {
            return false;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = chr((0xff << (8 - $rest)) & 0xff);
        return (($ip_bin[$bytes] & $mask) === ($net_bin[$bytes] & $mask));
    }

    /** The client's address, as the web server saw it (no proxy headers: they can be forged). */
    public static function client_ip(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        /** The client's IP, for sites behind a trusted proxy that can tell the real one. */
        $ip = (string) apply_filters('concierge_client_ip', $ip);
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /** Presets for the IP allowlist: the documented ranges AI clients call from. */
    public static function known_ranges(): array
    {
        return [
            'anthropic' => ['label' => 'Anthropic (Claude)', 'ranges' => ['160.79.104.0/21']],
        ];
    }
}

<?php

/**
 * The plugin's settings: one option, read once per request.
 *
 * Sanitising happens here, by type, whatever wrote the value (the admin app, WP-CLI, a
 * test): an unknown key is dropped, a value of the wrong kind falls back to the default.
 */

declare(strict_types=1);

namespace Concierge;

final class Settings
{
    /** @var array<string,mixed>|null */
    private static ?array $cache = null;

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'enabled' => true,
            'exposure' => 'direct',
            'modules' => [
                'site' => true, 'content' => true, 'blocks' => true, 'media' => true,
                'taxonomies' => true, 'comments' => true, 'users' => true, 'appearance' => true,
                'settings' => true, 'extensions' => true, 'maintenance' => true,
                'woocommerce' => true, 'seo' => true, 'elementor' => true, 'acf' => true,
                'languages' => true, 'developer' => false, 'abilities' => false,
            ],
            'disabled_tools' => [],
            'third_party' => [],
            'draft_only' => false,
            'protected_posts' => [],
            'post_types' => [],
            'bulk_limit' => 50,
            'rate_limit' => 120,
            'ip_allowlist' => [],
            'allowed_origins' => [],
            'roles' => ['administrator', 'editor'],
            'brief' => '',
            'access_ttl' => HOUR_IN_SECONDS,
            'refresh_ttl' => 30 * DAY_IN_SECONDS,
            'dcr' => true,
            'cimd' => true,
            'trusted_clients_only' => false,
            'log_retention' => 90,
            'log_arguments' => true,
            'expose_abilities' => false,
            'delete_data' => false,
            'confirm_destructive' => true,
        ];
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        if (self::$cache === null) {
            $stored = get_option(CONCIERGE_OPTION, []);
            self::$cache = self::sanitize(is_array($stored) ? $stored : []);
        }
        return self::$cache;
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? self::defaults()[$key] ?? null;
    }

    /** @param array<string,mixed> $changes */
    public static function update(array $changes): void
    {
        $next = self::sanitize(array_merge(self::all(), $changes));
        update_option(CONCIERGE_OPTION, $next, true);
        self::$cache = $next;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function module_enabled(string $module): bool
    {
        $modules = self::get('modules');
        return !empty($modules[$module]);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function sanitize(array $input): array
    {
        $defaults = self::defaults();
        $out = [];
        foreach ($defaults as $key => $default) {
            $value = $input[$key] ?? $default;
            $as_array = is_array($value) ? $value : [];
            $out[$key] = match (true) {
                is_bool($default) => is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default),
                is_int($default) => is_numeric($value) ? self::clamp($key, (int) $value) : $default,
                $key === 'modules' => self::sanitize_modules($as_array, $default),
                is_array($default) => self::sanitize_list($key, $as_array),
                $key === 'exposure' => in_array($value, ['direct', 'gateway', 'hybrid'], true) ? $value : $default,
                $key === 'brief' => sanitize_textarea_field(is_string($value) ? $value : ''),
                default => is_string($value) ? sanitize_text_field($value) : $default,
            };
        }
        return $out;
    }

    /** Numbers within the range that makes sense for each one. */
    private static function clamp(string $key, int $value): int
    {
        [$min, $max] = match ($key) {
            'access_ttl' => [300, DAY_IN_SECONDS],
            'refresh_ttl' => [HOUR_IN_SECONDS, 5 * YEAR_IN_SECONDS],
            'bulk_limit' => [1, 500],
            'rate_limit' => [0, 10000], // 0: no limit
            'log_retention' => [0, 3650],
            default => [0, PHP_INT_MAX],
        };
        return max($min, min($max, $value));
    }

    /**
     * @param array<string,mixed> $value
     * @param array<string,bool> $default
     * @return array<string,bool>
     */
    private static function sanitize_modules(array $value, array $default): array
    {
        $out = [];
        foreach ($default as $module => $on) {
            $out[$module] = array_key_exists($module, $value) ? (bool) $value[$module] : $on;
        }
        return $out;
    }

    /**
     * @param array<int|string,mixed> $value
     * @return list<int|string>
     */
    private static function sanitize_list(string $key, array $value): array
    {
        $value = array_values(array_filter($value, static fn ($v): bool => is_scalar($v) && $v !== ''));
        return match ($key) {
            'protected_posts' => array_values(array_unique(array_filter(array_map('absint', $value)))),
            'roles', 'post_types' => array_values(array_unique(array_map('sanitize_key', array_map('strval', $value)))),
            'ip_allowlist' => array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $value), [self::class, 'is_ip_or_cidr'])),
            'allowed_origins' => array_values(array_filter(array_map(static fn ($v): string => untrailingslashit(esc_url_raw(trim((string) $v))), $value))),
            default => array_values(array_unique(array_map(static fn ($v): string => sanitize_text_field((string) $v), $value))),
        };
    }

    public static function is_ip_or_cidr(string $value): bool
    {
        [$ip, $bits] = array_pad(explode('/', $value, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        $max = str_contains((string) $ip, ':') ? 128 : 32;
        return ctype_digit($bits) && (int) $bits <= $max;
    }
}

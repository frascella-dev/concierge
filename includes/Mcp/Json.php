<?php

/**
 * JSON for the wire: compact, UTF-8 as is, and empty objects that stay objects.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

final class Json
{
    public static function encode(mixed $value): string
    {
        $json = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        return is_string($json) ? $json : 'null';
    }

    /**
     * A JSON Schema as WordPress keeps it (PHP arrays) → as MCP clients expect it: `properties`
     * and similar maps that are empty become {} rather than [].
     *
     * @param array<string,mixed> $schema
     */
    public static function schema(array $schema): object|array
    {
        $out = [];
        foreach ($schema as $key => $value) {
            if (in_array($key, ['properties', 'patternProperties', '$defs', 'definitions'], true) && is_array($value)) {
                $map = [];
                foreach ($value as $name => $sub) {
                    $map[$name] = is_array($sub) ? self::schema($sub) : $sub;
                }
                $out[$key] = $map === [] ? new \stdClass() : $map;
            } elseif (in_array($key, ['items', 'additionalProperties', 'not', 'if', 'then', 'else', 'contains'], true) && is_array($value) && !array_is_list($value)) {
                $out[$key] = self::schema($value);
            } elseif (in_array($key, ['anyOf', 'oneOf', 'allOf'], true) && is_array($value)) {
                $out[$key] = array_map(static fn ($s) => is_array($s) ? self::schema($s) : $s, $value);
            } elseif (in_array($key, ['context', 'arg_options', 'readonly'], true)) {
                // WordPress REST keywords: meaningless to a model.
                continue;
            } else {
                $out[$key] = $value;
            }
        }
        return $out === [] ? new \stdClass() : $out;
    }

    /** Whether a PHP value is a JSON object once encoded (an associative array or an object). */
    public static function is_object_like(mixed $value): bool
    {
        return is_object($value) || (is_array($value) && ($value === [] || !array_is_list($value)));
    }
}

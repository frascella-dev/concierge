<?php

/**
 * JSON Schema pieces the modules share, so the same argument reads the same everywhere.
 */

declare(strict_types=1);

namespace Concierge\Abilities;

final class Schema
{
    /** @return array<string,mixed> */
    public static function id(string $what = 'content'): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'description' => "The {$what} id."];
    }

    /** @return array<string,array<string,mixed>> */
    public static function paging(int $default = 20, int $max = 100): array
    {
        return [
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $max, 'default' => $default],
        ];
    }

    /** @return array<string,mixed> */
    public static function format_out(): array
    {
        return [
            'type' => 'string',
            'enum' => ['markdown', 'html', 'blocks', 'text'],
            'default' => 'markdown',
            'description' => 'markdown (default; rich blocks stay as block markup), html (rendered), blocks (raw block markup), text (plain).',
        ];
    }

    /** The writable fields of a post, shared by content_create and content_update. @return array<string,array<string,mixed>> */
    public static function post_fields(): array
    {
        return [
            'title' => ['type' => 'string'],
            'content' => ['type' => 'string', 'description' => 'The body. Markdown is converted to blocks; block markup and HTML are accepted too (see format).'],
            'format' => ['type' => 'string', 'enum' => ['auto', 'markdown', 'html', 'blocks'], 'default' => 'auto', 'description' => 'How content is written. auto detects it.'],
            'excerpt' => ['type' => 'string'],
            'status' => ['type' => 'string', 'enum' => ['draft', 'pending', 'publish', 'future', 'private'], 'description' => 'publish with a future date schedules it.'],
            'slug' => ['type' => 'string'],
            'date' => ['type' => 'string', 'description' => 'Publication date, ISO 8601 (a future date with status publish schedules the post).'],
            'parent' => ['type' => 'integer', 'minimum' => 0],
            'menu_order' => ['type' => 'integer'],
            'author' => ['type' => 'integer', 'minimum' => 1],
            'terms' => ['type' => 'object', 'description' => 'Per taxonomy, the terms by name or id, e.g. {"category":["News"],"post_tag":["ai","wordpress"]}. Replaces the post\'s terms in each taxonomy given. Missing names are created.', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => ['string', 'integer']]]],
            'featured_image' => ['type' => ['integer', 'string', 'null'], 'description' => 'A media id, an image URL to download into the media library, or null to remove it.'],
            'template' => ['type' => 'string', 'description' => 'Page template slug (see site_info).'],
            'comment_status' => ['type' => 'string', 'enum' => ['open', 'closed']],
            'sticky' => ['type' => 'boolean'],
            'password' => ['type' => 'string', 'description' => 'Password-protects the content; empty string removes it.'],
            'meta' => ['type' => 'object', 'description' => 'Custom fields to set ({"key": value}); null deletes one. Plugin-private fields (leading underscore) are refused.'],
            'language' => ['type' => 'string', 'description' => 'Language code, with Polylang or WPML.'],
        ];
    }
}

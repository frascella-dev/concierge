<?php

/**
 * Keeps a block's HTML in step with attributes that show in it.
 *
 * Most block attributes live in the block comment, but some are mirrored in the saved HTML
 * (a heading's level is its tag, an alignment is a class). Changing only the comment would
 * leave the editor with a block it calls invalid; for the common cases the HTML is updated
 * too. Anything else stays as the block was saved.
 */

declare(strict_types=1);

namespace Concierge\Content;

final class BlockMarkup
{
    /**
     * @param array<string,mixed> $block
     * @param array<string,mixed> $changed the attributes just set
     * @return array<string,mixed>
     */
    public static function sync(array $block, array $changed): array
    {
        $name = (string) $block['blockName'];

        if ($name === 'core/heading' && array_key_exists('level', $changed)) {
            $level = max(1, min(6, (int) ($changed['level'] ?? 2)));
            if ($level === 2) {
                unset($block['attrs']['level']);
            }
            $block = self::map_html($block, static fn (string $html) => (string) preg_replace('/<(\/?)h[1-6]\b/i', '<$1h' . $level, $html));
        }

        if ($name === 'core/list' && array_key_exists('ordered', $changed)) {
            $tag = !empty($changed['ordered']) ? 'ol' : 'ul';
            if (empty($changed['ordered'])) {
                unset($block['attrs']['ordered']);
            }
            // Only the list's own wrapper: nested lists are separate blocks.
            $block = self::map_html($block, static fn (string $html) => (string) preg_replace('/<(\/?)(ul|ol)\b/i', '<$1' . $tag, $html));
        }

        $align_attr = match ($name) {
            'core/heading', 'core/post-title' => 'textAlign',
            'core/paragraph' => 'align',
            default => null,
        };
        if ($align_attr !== null && array_key_exists($align_attr, $changed)) {
            $align = (string) ($changed[$align_attr] ?? '');
            $block = self::map_html($block, static function (string $html) use ($align): string {
                return (string) preg_replace_callback('/^(\s*<[a-z0-9]+)([^>]*)>/i', static function ($m) use ($align) {
                    $attrs = $m[2];
                    $classes = [];
                    if (preg_match('/\sclass="([^"]*)"/', $attrs, $c)) {
                        $classes = array_filter(explode(' ', $c[1]), static fn ($x) => !str_starts_with($x, 'has-text-align-'));
                        $attrs = (string) preg_replace('/\sclass="[^"]*"/', '', $attrs);
                    }
                    if (in_array($align, ['left', 'center', 'right'], true)) {
                        $classes[] = 'has-text-align-' . $align;
                    }
                    $class = $classes === [] ? '' : ' class="' . implode(' ', $classes) . '"';
                    return $m[1] . $class . $attrs . '>';
                }, $html, 1);
            });
        }

        return $block;
    }

    /**
     * Applies $change to the block's own HTML: the first chunk (opening tag) and, for the
     * closing tag, the last one.
     *
     * @param array<string,mixed> $block
     * @return array<string,mixed>
     */
    private static function map_html(array $block, callable $change): array
    {
        $content = (array) $block['innerContent'];
        $strings = array_keys(array_filter($content, 'is_string'));
        if ($strings === []) {
            return $block;
        }
        $first = $strings[0];
        $last = end($strings);
        $content[$first] = $change((string) $content[$first]);
        if ($last !== $first) {
            $content[$last] = $change((string) $content[$last]);
        }
        $block['innerContent'] = $content;
        $block['innerHTML'] = $change((string) $block['innerHTML']);
        return $block;
    }
}

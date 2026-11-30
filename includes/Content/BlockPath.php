<?php

/**
 * A post's blocks as a tree addressed by paths ("0", "2.1", "3.0.2"), so an AI can read a
 * long page as an outline and change one block without resending the rest.
 *
 * Paths count only real blocks: the whitespace WordPress keeps between blocks is skipped.
 * Edits work on the parsed tree and are serialised back with WordPress's own serializer.
 */

declare(strict_types=1);

namespace Concierge\Content;

use WP_Error;

final class BlockPath
{
    /**
     * @param list<array<string,mixed>> $blocks parsed blocks
     * @return list<array<string,mixed>> the outline
     */
    public static function outline(array $blocks, int $depth = 99, string $prefix = '', bool $html = false): array
    {
        $out = [];
        foreach (self::real($blocks) as $i => $block) {
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $node = [
                'path' => $path,
                'block' => $block['blockName'] ?? 'core/freeform',
            ];
            if (!empty($block['attrs'])) {
                $node['attrs'] = $block['attrs'];
            }
            $text = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags(self::own_html($block))));
            if ($text !== '') {
                $node['text'] = mb_strlen($text) > 160 ? mb_substr($text, 0, 160) . '…' : $text;
            }
            if ($html) {
                $node['html'] = trim(self::own_html($block));
            }
            $children = self::real((array) ($block['innerBlocks'] ?? []));
            if ($children !== []) {
                $node['children'] = $depth > 1 ? self::outline((array) $block['innerBlocks'], $depth - 1, $path, $html) : count($children);
            }
            $out[] = $node;
        }
        return $out;
    }

    /**
     * Applies edits in order. Each one sees the result of the previous one.
     *
     * @param list<array<string,mixed>> $blocks
     * @param list<array<string,mixed>> $operations
     * @return list<array<string,mixed>>|WP_Error
     */
    public static function apply(array $blocks, array $operations, string $post_type = 'post'): array|WP_Error
    {
        foreach ($operations as $n => $op) {
            $kind = (string) ($op['op'] ?? '');
            $path = (string) ($op['path'] ?? '');
            $result = match ($kind) {
                'insert' => self::insert($blocks, $path, (string) ($op['position'] ?? 'after'), self::parse_content($op, $post_type)),
                'replace' => self::replace($blocks, $path, self::parse_content($op, $post_type)),
                'remove' => self::replace($blocks, $path, []),
                'update_attrs' => self::update($blocks, $path, static function (array $block) use ($op): array {
                    $attrs = array_merge((array) $block['attrs'], (array) ($op['attrs'] ?? []));
                    $block['attrs'] = array_filter($attrs, static fn ($v) => $v !== null);
                    return BlockMarkup::sync($block, (array) ($op['attrs'] ?? []));
                }),
                'replace_text' => self::update($blocks, $path, static function (array $block) use ($op): array|WP_Error {
                    $find = (string) ($op['find'] ?? '');
                    if ($find === '') {
                        return new WP_Error('invalid_operation', 'replace_text needs find.');
                    }
                    $count = 0;
                    $replace = (string) ($op['replace'] ?? '');
                    foreach ($block['innerContent'] as $k => $chunk) {
                        if (is_string($chunk)) {
                            $block['innerContent'][$k] = str_replace($find, $replace, $chunk, $c);
                            $count += $c;
                        }
                    }
                    if ($count === 0) {
                        return new WP_Error('not_found', sprintf('The text "%s" is not in that block.', $find));
                    }
                    $block['innerHTML'] = str_replace($find, $replace, (string) $block['innerHTML']);
                    return $block;
                }),
                'move' => self::move($blocks, $path, (string) ($op['to'] ?? ''), (string) ($op['position'] ?? 'after')),
                default => new WP_Error('invalid_operation', sprintf('Unknown op "%s": use insert, replace, remove, update_attrs, replace_text or move.', $kind)),
            };
            if (is_wp_error($result)) {
                return new WP_Error($result->get_error_code(), sprintf('Operation %d (%s %s): %s', $n + 1, $kind, $path, $result->get_error_message()), ['status' => 400]);
            }
            $blocks = $result;
        }
        return $blocks;
    }

    /** @return list<array<string,mixed>>|WP_Error */
    private static function parse_content(array $op, string $post_type): array|WP_Error
    {
        if (!isset($op['content']) || !is_string($op['content']) || trim($op['content']) === '') {
            return new WP_Error('invalid_operation', 'content is required (Markdown or block markup).');
        }
        $markup = Format::input($op['content'], (string) ($op['format'] ?? 'auto'), $post_type);
        return array_values(array_filter(parse_blocks($markup), [self::class, 'is_real']));
    }

    /**
     * @param list<array<string,mixed>>                $blocks
     * @param list<array<string,mixed>>|WP_Error        $new
     * @return list<array<string,mixed>>|WP_Error
     */
    private static function insert(array $blocks, string $path, string $position, array|WP_Error $new): array|WP_Error
    {
        if (is_wp_error($new)) {
            return $new;
        }
        if ($path === '' || $path === 'end') {
            return array_merge($blocks, self::spaced($new));
        }
        if ($path === 'start') {
            return array_merge(self::spaced($new), $blocks);
        }
        if (in_array($position, ['inside_start', 'inside_end'], true)) {
            return self::update($blocks, $path, static function (array $block) use ($new, $position): array|WP_Error {
                if (self::real((array) $block['innerBlocks']) === [] && !self::accepts_children($block)) {
                    return new WP_Error('invalid_operation', sprintf('%s does not hold other blocks.', $block['blockName']));
                }
                return self::with_children($block, $position === 'inside_start'
                    ? array_merge($new, self::real((array) $block['innerBlocks']))
                    : array_merge(self::real((array) $block['innerBlocks']), $new));
            });
        }
        [$parent, $index] = self::split($path);
        $offset = $position === 'before' ? 0 : 1;
        return self::splice_at($blocks, $parent, $index, $offset, 0, $new);
    }

    /**
     * @param list<array<string,mixed>>          $blocks
     * @param list<array<string,mixed>>|WP_Error  $new
     * @return list<array<string,mixed>>|WP_Error
     */
    private static function replace(array $blocks, string $path, array|WP_Error $new): array|WP_Error
    {
        if (is_wp_error($new)) {
            return $new;
        }
        [$parent, $index] = self::split($path);
        return self::splice_at($blocks, $parent, $index, 0, 1, $new);
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>|WP_Error
     */
    private static function move(array $blocks, string $from, string $to, string $position): array|WP_Error
    {
        $block = self::get($blocks, $from);
        if ($block === null) {
            return new WP_Error('not_found', 'No block at that path.');
        }
        if ($to === '' || str_starts_with($to . '.', $from . '.')) {
            return new WP_Error('invalid_operation', 'to must be another block\'s path, outside the one moved.');
        }
        // Insert first (paths before the removal are still valid), then remove the original,
        // whose path shifts by one when the insertion lands before it at the same level.
        $inserted = self::insert($blocks, $to, $position, [$block]);
        if (is_wp_error($inserted)) {
            return $inserted;
        }
        [$from_parent, $from_index] = self::split($from);
        [$to_parent, $to_index] = self::split($to);
        if ($from_parent === $to_parent && ($to_index < $from_index || ($to_index === $from_index && $position === 'before'))) {
            $from_index++;
        }
        $from = ($from_parent === '' ? '' : $from_parent . '.') . $from_index;
        return self::replace($inserted, $from, []);
    }

    /**
     * Changes the block at $path with $change.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>|WP_Error
     */
    private static function update(array $blocks, string $path, callable $change): array|WP_Error
    {
        $indexes = self::indexes($path);
        if ($indexes === null) {
            return new WP_Error('invalid_path', 'Paths look like "0", "2.1".');
        }
        return self::update_in($blocks, $indexes, $change);
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @param list<int>                 $indexes
     * @return list<array<string,mixed>>|WP_Error
     */
    private static function update_in(array $blocks, array $indexes, callable $change): array|WP_Error
    {
        $real = self::real_keys($blocks);
        $i = array_shift($indexes);
        if (!isset($real[$i])) {
            return new WP_Error('not_found', 'No block at that path. Read the outline again with blocks_get.');
        }
        $key = $real[$i];
        if ($indexes === []) {
            $changed = $change($blocks[$key]);
            if (is_wp_error($changed)) {
                return $changed;
            }
            $blocks[$key] = $changed;
            return $blocks;
        }
        $children = self::update_in((array) $blocks[$key]['innerBlocks'], $indexes, $change);
        if (is_wp_error($children)) {
            return $children;
        }
        $blocks[$key] = self::with_children($blocks[$key], self::real($children));
        return $blocks;
    }

    /**
     * Replaces $remove children from $index (+$offset) of the block at $parent with $new.
     *
     * @param list<array<string,mixed>> $blocks
     * @param list<array<string,mixed>> $new
     * @return list<array<string,mixed>>|WP_Error
     */
    private static function splice_at(array $blocks, string $parent, int $index, int $offset, int $remove, array $new): array|WP_Error
    {
        $splice = static function (array $list) use ($index, $offset, $remove, $new): array|WP_Error {
            $real = self::real($list);
            if ($index >= count($real) || $index < 0) {
                return new WP_Error('not_found', 'No block at that path. Read the outline again with blocks_get.');
            }
            array_splice($real, $index + $offset, $remove, $new);
            return $real;
        };
        if ($parent === '') {
            $result = $splice($blocks);
            return is_wp_error($result) ? $result : self::spaced($result);
        }
        return self::update($blocks, $parent, static function (array $block) use ($splice): array|WP_Error {
            $children = $splice((array) $block['innerBlocks']);
            return is_wp_error($children) ? $children : self::with_children($block, $children);
        });
    }

    /**
     * A block with new children: innerContent is rebuilt around them, keeping the wrapper
     * markup before the first child and after the last one.
     *
     * @param array<string,mixed>       $block
     * @param list<array<string,mixed>> $children
     * @return array<string,mixed>
     */
    private static function with_children(array $block, array $children): array
    {
        $content = (array) $block['innerContent'];
        $first = array_search(null, $content, true);
        $last = $first === false ? false : max(array_keys($content, null, true));
        if ($first === false) {
            // No children before: put them in the middle of the wrapper (before its closing tag).
            $html = implode('', array_filter($content, 'is_string'));
            $cut = strrpos($html, '</');
            $open = $cut === false ? $html : substr($html, 0, $cut);
            $close = $cut === false ? '' : substr($html, $cut);
        } else {
            $open = implode('', array_filter(array_slice($content, 0, (int) $first), 'is_string'));
            $close = implode('', array_filter(array_slice($content, (int) $last + 1), 'is_string'));
        }
        $inner = [$open];
        foreach ($children as $i => $child) {
            if ($i > 0) {
                $inner[] = "\n\n";
            }
            $inner[] = null;
        }
        $inner[] = $close;
        $block['innerBlocks'] = array_values($children);
        $block['innerContent'] = $inner;
        return $block;
    }

    /** @param array<string,mixed> $block */
    private static function accepts_children(array $block): bool
    {
        $type = \WP_Block_Type_Registry::get_instance()->get_registered((string) $block['blockName']);
        return in_array($block['blockName'], ['core/group', 'core/column', 'core/columns', 'core/cover', 'core/quote', 'core/list', 'core/buttons', 'core/details', 'core/media-text'], true)
            || ($type && !empty($type->allowed_blocks));
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @return array<string,mixed>|null
     */
    public static function get(array $blocks, string $path): ?array
    {
        $indexes = self::indexes($path);
        if ($indexes === null) {
            return null;
        }
        $list = $blocks;
        $block = null;
        foreach ($indexes as $i) {
            $real = self::real($list);
            if (!isset($real[$i])) {
                return null;
            }
            $block = $real[$i];
            $list = (array) $block['innerBlocks'];
        }
        return $block;
    }

    /** @return list<int>|null */
    private static function indexes(string $path): ?array
    {
        if (!preg_match('/^\d+(\.\d+)*$/', $path)) {
            return null;
        }
        return array_map('intval', explode('.', $path));
    }

    /** @return array{0:string,1:int} parent path and index within it */
    private static function split(string $path): array
    {
        $parts = explode('.', $path);
        $index = (int) array_pop($parts);
        return [implode('.', $parts), $index];
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function real(array $blocks): array
    {
        return array_values(array_filter($blocks, [self::class, 'is_real']));
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @return list<int> real index → key in $blocks
     */
    private static function real_keys(array $blocks): array
    {
        return array_keys(array_filter($blocks, [self::class, 'is_real']));
    }

    /** @param array<string,mixed> $block */
    public static function is_real(array $block): bool
    {
        return $block['blockName'] !== null || trim((string) $block['innerHTML']) !== '';
    }

    /**
     * Top-level blocks separated by blank lines, as the editor saves them.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    private static function spaced(array $blocks): array
    {
        return self::real($blocks);
    }

    /** @param list<array<string,mixed>> $blocks */
    public static function serialize(array $blocks): string
    {
        return implode("\n\n", array_map('serialize_block', self::real($blocks)));
    }

    /** The block's own HTML, without its children's. @param array<string,mixed> $block */
    private static function own_html(array $block): string
    {
        return implode('', array_filter((array) ($block['innerContent'] ?? []), 'is_string'));
    }
}

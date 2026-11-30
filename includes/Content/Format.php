<?php

/**
 * Content in and out: Markdown, HTML or block markup in; Markdown, HTML, blocks or text out.
 */

declare(strict_types=1);

namespace Concierge\Content;

final class Format
{
    public const OUTPUT = ['markdown', 'html', 'blocks', 'text'];
    public const INPUT = ['auto', 'markdown', 'html', 'blocks'];

    public static function output(string $content, string $format): string
    {
        return match ($format) {
            'blocks' => $content,
            'html' => (string) apply_filters('the_content', $content), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter
            'text' => trim((string) preg_replace("/\n{3,}/", "\n\n", wp_strip_all_tags(do_blocks($content)))),
            default => MarkdownWriter::from_content($content),
        };
    }

    /**
     * What gets stored. Block-editor post types get blocks; post types edited in the classic
     * editor get HTML.
     */
    public static function input(string $content, string $format = 'auto', string $post_type = 'post'): string
    {
        if ($format === 'auto') {
            $format = self::detect($content);
        }
        $classic = function_exists('use_block_editor_for_post_type') && !use_block_editor_for_post_type($post_type);
        if ($classic) {
            return match ($format) {
                'markdown' => Markdown::to_html($content),
                'blocks' => (string) preg_replace('/<!--\s+\/?wp:[^>]*-->\n?/', '', $content),
                default => $content,
            };
        }
        return match ($format) {
            'blocks' => $content,
            'html' => HtmlToBlocks::convert($content),
            default => Markdown::to_blocks($content),
        };
    }

    public static function detect(string $content): string
    {
        $trimmed = ltrim($content);
        if (str_starts_with($trimmed, '<!-- wp:')) {
            // Block markup, possibly mixed with Markdown: to_blocks handles both.
            return preg_match('/^\s*[^<\s]/m', (string) preg_replace('/<!--.*?-->/s', '', $content)) ? 'markdown' : 'blocks';
        }
        if (preg_match('/^<(p|h[1-6]|ul|ol|div|figure|table|blockquote|section|pre|img)\b/i', $trimmed)) {
            return 'html';
        }
        return 'markdown';
    }
}

<?php

/**
 * Block markup or HTML → Markdown, for content an AI reads.
 *
 * Simple blocks (paragraphs, headings, lists, quotes, code, plain images, tables,
 * separators) become Markdown. Anything richer (columns, groups, covers, blocks with
 * colours or custom classes, dynamic blocks) stays as its block markup, verbatim: the AI can
 * read it, keep it, and Markdown::to_blocks() lets it pass through untouched on the way back.
 */

declare(strict_types=1);

namespace Concierge\Content;

final class MarkdownWriter
{
    /** Blocks that become Markdown, and the attributes they may carry without losing anything. */
    private const SIMPLE = [
        'core/paragraph' => [],
        'core/heading' => ['level'],
        'core/list' => ['ordered', 'start'],
        'core/list-item' => [],
        'core/quote' => [],
        'core/code' => [],
        'core/preformatted' => [],
        'core/separator' => [],
        'core/image' => ['id', 'sizeSlug', 'linkDestination'],
        'core/table' => ['hasFixedLayout'],
    ];

    public static function from_content(string $content): string
    {
        if (!has_blocks($content)) {
            return self::from_html(wpautop($content));
        }
        $out = [];
        foreach (parse_blocks($content) as $block) {
            $md = self::block($block);
            if ($md !== '') {
                $out[] = $md;
            }
        }
        return implode("\n\n", $out);
    }

    /** @param array<string,mixed> $block */
    private static function block(array $block): string
    {
        $name = $block['blockName'];
        if ($name === null) {
            $html = trim((string) $block['innerHTML']);
            return $html === '' ? '' : self::from_html($html);
        }
        if ($name === 'core/embed' && !empty($block['attrs']['url'])
            && array_diff(array_keys($block['attrs']), ['url', 'type', 'providerNameSlug', 'responsive']) === []) {
            // A bare URL on its own line comes back as the same embed.
            return (string) $block['attrs']['url'];
        }
        if (!self::is_simple($block)) {
            return trim(serialize_block($block));
        }
        $html = self::static_html($block);
        if ($name === 'core/image' && (str_contains($html, '<figcaption') || str_contains($html, '<a '))) {
            return trim(serialize_block($block));
        }
        return self::from_html($html);
    }

    /** @param array<string,mixed> $block */
    private static function is_simple(array $block): bool
    {
        $name = (string) $block['blockName'];
        if (!array_key_exists($name, self::SIMPLE)) {
            return false;
        }
        $extra = array_diff(array_keys((array) $block['attrs']), self::SIMPLE[$name]);
        if ($extra !== []) {
            return false;
        }
        foreach ((array) $block['innerBlocks'] as $inner) {
            if (!self::is_simple($inner)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $block */
    private static function static_html(array $block): string
    {
        $html = '';
        $i = 0;
        foreach ((array) $block['innerContent'] as $chunk) {
            $html .= is_string($chunk) ? $chunk : self::static_html($block['innerBlocks'][$i++]);
        }
        return $html;
    }

    public static function from_html(string $html): string
    {
        if (!class_exists(\DOMDocument::class)) {
            return trim(wp_strip_all_tags($html));
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) {
            return trim(wp_strip_all_tags($html));
        }
        $md = self::blocks($body, 0);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $md));
    }

    private static function blocks(\DOMNode $parent, int $depth): string
    {
        $out = [];
        $inline = '';
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && self::is_block_tag(strtolower($node->tagName))) {
                if (trim($inline) !== '') {
                    $out[] = trim($inline);
                }
                $inline = '';
                $md = self::block_element($node, $depth);
                if ($md !== '') {
                    $out[] = $md;
                }
            } else {
                $inline .= self::inline_node($node);
            }
        }
        if (trim($inline) !== '') {
            $out[] = trim($inline);
        }
        return implode("\n\n", $out);
    }

    private static function is_block_tag(string $tag): bool
    {
        return in_array($tag, ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre', 'hr', 'table', 'figure', 'div', 'section', 'article', 'header', 'footer', 'aside', 'main', 'nav', 'iframe', 'video', 'audio', 'details', 'dl', 'form'], true);
    }

    private static function block_element(\DOMElement $node, int $depth): string
    {
        $tag = strtolower($node->tagName);
        switch ($tag) {
            case 'p':
                return trim(self::inline_children($node));
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                return str_repeat('#', (int) $tag[1]) . ' ' . trim(self::inline_children($node));
            case 'ul': case 'ol':
                return self::list($node, $tag === 'ol', $depth);
            case 'blockquote':
                $inner = self::blocks($node, $depth);
                return implode("\n", array_map(static fn ($l) => rtrim('> ' . $l), explode("\n", $inner)));
            case 'pre':
                $code = $node->getElementsByTagName('code')->item(0);
                $lang = '';
                if ($code instanceof \DOMElement && preg_match('/language-([\w+#.-]+)/', $code->getAttribute('class'), $m)) {
                    $lang = $m[1];
                }
                $text = rtrim(($code ?? $node)->textContent, "\n");
                $fence = str_contains($text, '```') ? '~~~' : '```';
                return $fence . $lang . "\n" . $text . "\n" . $fence;
            case 'hr':
                return '---';
            case 'table':
                return self::table($node);
            case 'figure':
                $parts = [];
                foreach ($node->childNodes as $child) {
                    if (!$child instanceof \DOMElement) {
                        continue;
                    }
                    $child_tag = strtolower($child->tagName);
                    if ($child_tag === 'figcaption') {
                        $parts[] = '*' . trim(self::inline_children($child)) . '*';
                    } elseif ($child_tag === 'table') {
                        $parts[] = self::table($child);
                    } else {
                        $parts[] = trim(self::inline_node($child));
                    }
                }
                return implode("\n\n", array_filter($parts));
            case 'div': case 'section': case 'article': case 'header': case 'footer': case 'aside': case 'main':
                return $node->hasAttributes() ? self::raw($node) : self::blocks($node, $depth);
            default:
                return self::raw($node);
        }
    }

    private static function list(\DOMElement $node, bool $ordered, int $depth): string
    {
        $lines = [];
        $n = max(1, (int) ($node->getAttribute('start') ?: 1));
        foreach ($node->childNodes as $li) {
            if (!$li instanceof \DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $marker = $ordered ? ($n++) . '. ' : '- ';
            $pad = str_repeat(' ', strlen($marker));
            $text = '';
            $nested = [];
            foreach ($li->childNodes as $part) {
                if ($part instanceof \DOMElement && in_array(strtolower($part->tagName), ['ul', 'ol'], true)) {
                    $nested[] = self::list($part, strtolower($part->tagName) === 'ol', $depth + 1);
                } elseif ($part instanceof \DOMElement && strtolower($part->tagName) === 'p') {
                    $text .= ($text !== '' ? "\n" : '') . trim(self::inline_children($part));
                } else {
                    $text .= self::inline_node($part);
                }
            }
            $item_lines = explode("\n", trim($text));
            $lines[] = $marker . array_shift($item_lines);
            foreach ($item_lines as $line) {
                $lines[] = $pad . $line;
            }
            foreach ($nested as $sub) {
                foreach (explode("\n", $sub) as $line) {
                    $lines[] = $pad . $line;
                }
            }
        }
        return implode("\n", $lines);
    }

    private static function table(\DOMElement $table): string
    {
        $rows = [];
        $header_done = false;
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            $is_header = false;
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $is_header = $is_header || strtolower($cell->tagName) === 'th';
                    $cells[] = str_replace(['|', "\n"], ['\|', ' '], trim(self::inline_children($cell)));
                }
            }
            $rows[] = ['cells' => $cells, 'header' => $is_header && !$header_done];
            if ($is_header) {
                $header_done = true;
            }
        }
        if ($rows === []) {
            return '';
        }
        $width = max(array_map(static fn ($r) => count($r['cells']), $rows));
        $line = static fn (array $cells): string => '| ' . implode(' | ', array_pad($cells, $width, '')) . ' |';
        $out = [];
        if ($rows[0]['header']) {
            $out[] = $line(array_shift($rows)['cells']);
        } else {
            $out[] = $line(array_fill(0, $width, ''));
        }
        $out[] = '|' . str_repeat(' --- |', $width);
        foreach ($rows as $row) {
            $out[] = $line($row['cells']);
        }
        return implode("\n", $out);
    }

    private static function inline_children(\DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::inline_node($child);
        }
        return $out;
    }

    private static function inline_node(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            $text = preg_replace('/\s+/u', ' ', $node->textContent);
            return self::escape((string) $text);
        }
        if (!$node instanceof \DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        $inner = static fn (): string => self::inline_children($node);
        switch ($tag) {
            case 'strong': case 'b':
                $text = trim($inner());
                return $text === '' ? '' : '**' . $text . '**';
            case 'em': case 'i':
                $text = trim($inner());
                return $text === '' ? '' : '*' . $text . '*';
            case 's': case 'del': case 'strike':
                return '~~' . $inner() . '~~';
            case 'code':
                $text = $node->textContent;
                $tick = str_contains($text, '`') ? '``' : '`';
                return $tick . $text . $tick;
            case 'a':
                $href = $node->getAttribute('href');
                $text = $inner();
                if ($href === '') {
                    return $text;
                }
                return '[' . $text . '](' . str_replace([' ', ')'], ['%20', '%29'], $href) . ')';
            case 'img':
                return '![' . str_replace([']', '['], '', $node->getAttribute('alt')) . '](' . str_replace([' ', ')'], ['%20', '%29'], $node->getAttribute('src')) . ')';
            case 'br':
                return "<br>";
            case 'span':
                return $node->hasAttributes() ? self::raw($node) : $inner();
            default:
                if (self::is_block_tag($tag)) {
                    return "\n\n" . self::block_element($node, 0) . "\n\n";
                }
                return self::raw($node);
        }
    }

    private static function raw(\DOMElement $node): string
    {
        return (string) $node->ownerDocument?->saveHTML($node);
    }

    private static function escape(string $text): string
    {
        // Only what would otherwise turn into formatting.
        $text = str_replace(['\\', '`', '*'], ['\\\\', '\`', '\*'], $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\_', $text);
        // Text that would read as a tag or an entity stays text.
        $text = (string) preg_replace('/<(?=[a-zA-Z\/!])/', '&lt;', $text);
        $text = (string) preg_replace('/&(?=#?[a-zA-Z0-9]+;)/', '&amp;', $text);
        return (string) preg_replace('/\[([^\]]*)\]\(/', '\[$1\](', $text);
    }
}

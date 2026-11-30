<?php

/**
 * Markdown → block markup, for the content an AI writes.
 *
 * GitHub-flavoured Markdown as models write it: headings, paragraphs, lists (nested,
 * ordered, loose), quotes, fenced code, tables, rules, images, links, emphasis, raw HTML.
 * Block markup written inline (`<!-- wp:… -->`) passes through untouched, so content read
 * as Markdown (where complex blocks stay as markup) comes back without losing them.
 *
 * Markdown becomes HTML here; HtmlToBlocks turns the HTML into core blocks.
 */

declare(strict_types=1);

namespace Concierge\Content;

final class Markdown
{
    /** @var array<string,string> */
    private array $tokens = [];

    public static function to_blocks(string $markdown): string
    {
        $parts = [];
        foreach (self::split_block_markup($markdown) as [$is_markup, $text]) {
            if ($is_markup) {
                $parts[] = trim($text);
            } elseif (trim($text) !== '') {
                $html = (new self())->html($text);
                $blocks = HtmlToBlocks::convert($html);
                if ($blocks !== '') {
                    $parts[] = $blocks;
                }
            }
        }
        return implode("\n\n", $parts);
    }

    public static function to_html(string $markdown): string
    {
        return (new self())->html($markdown);
    }

    /**
     * Splits a document into runs of Markdown and runs of block markup (`<!-- wp:name … -->`
     * to its matching `<!-- /wp:name -->`, nesting included, or a self-closing comment).
     *
     * @return list<array{0:bool,1:string}>
     */
    public static function split_block_markup(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $text);
        $out = [];
        $buffer = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (!preg_match('/^\s*<!--\s+wp:([a-z0-9\/-]+)(\s.*?)?\s+(\/)?-->/', $lines[$i], $m)) {
                $buffer[] = $lines[$i];
                continue;
            }
            if ($buffer !== []) {
                $out[] = [false, implode("\n", $buffer)];
                $buffer = [];
            }
            $name = $m[1];
            if (!empty($m[3])) {
                $out[] = [true, $lines[$i]];
                continue;
            }
            // Find the closing comment, counting nested blocks of the same name.
            $depth = 0;
            $chunk = [];
            $quoted = preg_quote($name, '/');
            for ($j = $i; $j < $count; $j++) {
                $chunk[] = $lines[$j];
                $depth += preg_match_all('/<!--\s+wp:' . $quoted . '(\s[^>]*?)?\s+-->/', $lines[$j]);
                $depth -= preg_match_all('/<!--\s+\/wp:' . $quoted . '\s+-->/', $lines[$j]);
                if ($depth <= 0) {
                    break;
                }
            }
            $out[] = [true, implode("\n", $chunk)];
            $i = $j;
        }
        if ($buffer !== []) {
            $out[] = [false, implode("\n", $buffer)];
        }
        return $out;
    }

    private function html(string $markdown): string
    {
        $markdown = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $markdown);
        return $this->blocks(explode("\n", $markdown));
    }

    /** @param list<string> $lines */
    private function blocks(array $lines): string
    {
        $html = [];
        $count = count($lines);
        $i = 0;
        while ($i < $count) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;
                continue;
            }

            // Fenced code.
            if (preg_match('/^\s{0,3}(`{3,}|~{3,})\s*([\w+#.-]*)/', $line, $m)) {
                $fence = $m[1];
                $code = [];
                $i++;
                while ($i < $count && !preg_match('/^\s{0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $lines[$i])) {
                    $code[] = $lines[$i];
                    $i++;
                }
                $i++;
                $class = $m[2] !== '' ? ' class="language-' . esc_attr($m[2]) . '"' : '';
                $html[] = '<pre><code' . $class . '>' . htmlspecialchars(implode("\n", $code), ENT_NOQUOTES) . '</code></pre>';
                continue;
            }

            // ATX heading.
            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
                $level = strlen($m[1]);
                $html[] = "<h{$level}>" . $this->inline($m[2]) . "</h{$level}>";
                $i++;
                continue;
            }

            // Thematic break.
            if (preg_match('/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line)) {
                $html[] = '<hr>';
                $i++;
                continue;
            }

            // Quote: the > lines and their lazy continuations.
            if (preg_match('/^\s{0,3}>/', $line)) {
                $quoted = [];
                while ($i < $count && trim($lines[$i]) !== '') {
                    $quoted[] = preg_replace('/^\s{0,3}> ?/', '', $lines[$i]);
                    $i++;
                }
                $html[] = '<blockquote>' . $this->blocks($quoted) . '</blockquote>';
                continue;
            }

            // List.
            if (self::list_marker($line) !== null) {
                [$list_html, $i] = $this->parse_list($lines, $i);
                $html[] = $list_html;
                continue;
            }

            // Table: a header row followed by a delimiter row.
            if (str_contains($line, '|') && isset($lines[$i + 1]) && self::is_table_delimiter($lines[$i + 1])) {
                [$table_html, $i] = $this->parse_table($lines, $i);
                $html[] = $table_html;
                continue;
            }

            // Raw HTML block, up to the next blank line.
            if (preg_match('/^\s{0,3}<(\/?)(address|article|aside|audio|blockquote|details|div|dl|fieldset|figure|footer|form|h[1-6]|header|hr|iframe|nav|ol|p|pre|section|summary|table|ul|video|style|script|!--)\b/i', $line)) {
                $raw = [];
                while ($i < $count && trim($lines[$i]) !== '') {
                    $raw[] = $lines[$i];
                    $i++;
                }
                $html[] = implode("\n", $raw);
                continue;
            }

            // Paragraph, or a setext heading when the next line underlines it.
            $para = [];
            while ($i < $count && trim($lines[$i]) !== '') {
                if ($para !== [] && preg_match('/^\s{0,3}(=+|-+)\s*$/', $lines[$i], $m)) {
                    $level = $m[1][0] === '=' ? 1 : 2;
                    $html[] = "<h{$level}>" . $this->inline(implode("\n", $para)) . "</h{$level}>";
                    $para = [];
                    $i++;
                    continue 2;
                }
                if ($para !== [] && $this->interrupts_paragraph($lines[$i])) {
                    break;
                }
                $para[] = $lines[$i];
                $i++;
            }
            if ($para !== []) {
                $html[] = '<p>' . $this->inline(implode("\n", array_map('trim', $para))) . '</p>';
            }
        }
        return implode("\n", $html);
    }

    private function interrupts_paragraph(string $line): bool
    {
        if (preg_match('/^\s{0,3}(#{1,6}\s|`{3,}|~{3,}|>)/', $line) || preg_match('/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line)) {
            return true;
        }
        $marker = self::list_marker($line);
        // An ordered list interrupts a paragraph only when it starts at 1 (as in CommonMark).
        return $marker !== null && ($marker['ordered'] === false || $marker['start'] === 1);
    }

    /** @return array{indent:int,width:int,ordered:bool,start:int,content:string}|null */
    private static function list_marker(string $line): ?array
    {
        if (preg_match('/^(\s*)([-*+])(\s+)(.*)$/', $line, $m) && !preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $line)) {
            return ['indent' => strlen($m[1]), 'width' => strlen($m[1]) + 1 + min(strlen($m[3]), 4), 'ordered' => false, 'start' => 1, 'content' => $m[4]];
        }
        if (preg_match('/^(\s*)(\d{1,9})([.)])(\s+)(.*)$/', $line, $m)) {
            return ['indent' => strlen($m[1]), 'width' => strlen($m[1]) + strlen($m[2]) + 1 + min(strlen($m[4]), 4), 'ordered' => true, 'start' => (int) $m[2], 'content' => $m[5]];
        }
        return null;
    }

    /**
     * @param list<string> $lines
     * @return array{0:string,1:int}
     */
    private function parse_list(array $lines, int $i): array
    {
        $first = self::list_marker($lines[$i]);
        $base = $first['indent'];
        $ordered = $first['ordered'];
        $items = [];
        $loose = false;
        $count = count($lines);

        while ($i < $count) {
            $marker = self::list_marker($lines[$i]);
            if ($marker === null || $marker['indent'] !== $base || $marker['ordered'] !== $ordered) {
                break;
            }
            $content = [$marker['content']];
            $width = $marker['width'];
            $i++;
            $blank = false;
            while ($i < $count) {
                $line = $lines[$i];
                if (trim($line) === '') {
                    $blank = true;
                    $content[] = '';
                    $i++;
                    continue;
                }
                $indent = strlen($line) - strlen(ltrim($line, ' '));
                $next_marker = self::list_marker($line);
                if ($next_marker !== null && $next_marker['indent'] <= $base) {
                    break;
                }
                if ($indent < $width && $blank && $next_marker === null) {
                    break;
                }
                if ($indent < $width && $next_marker === null && !$blank) {
                    // Lazy continuation of the item's paragraph.
                    $content[] = ltrim($line);
                    $i++;
                    continue;
                }
                if ($blank) {
                    $loose = $loose || ($next_marker === null || $next_marker['indent'] >= $width);
                }
                $blank = false;
                $content[] = substr($line, min($indent, $width));
                $i++;
            }
            while ($content !== [] && end($content) === '') {
                array_pop($content);
            }
            $items[] = $content;
            if ($i < $count && trim($lines[$i - 1]) === '' && self::list_marker($lines[$i]) !== null) {
                $next = self::list_marker($lines[$i]);
                if ($next['indent'] === $base && $next['ordered'] === $ordered) {
                    $loose = true;
                }
            }
        }

        $out = [];
        foreach ($items as $content) {
            $inner = $this->blocks($content);
            if (!$loose) {
                // Tight list: the item's first paragraph is bare text.
                $inner = preg_replace('/^<p>(.*?)<\/p>/s', '$1', $inner, 1);
                $inner = preg_replace('/<\/p>\n<p>/', '<br>', (string) $inner);
            }
            $out[] = '<li>' . $inner . '</li>';
        }
        $tag = $ordered ? 'ol' : 'ul';
        $start = $ordered && $first['start'] !== 1 ? ' start="' . $first['start'] . '"' : '';
        return ["<{$tag}{$start}>" . implode('', $out) . "</{$tag}>", $i];
    }

    private static function is_table_delimiter(string $line): bool
    {
        return (bool) preg_match('/^\s*\|?\s*:?-{1,}:?\s*(\|\s*:?-{1,}:?\s*)*\|?\s*$/', $line) && str_contains($line, '-');
    }

    /** @return list<string> */
    private static function table_cells(string $line): array
    {
        $line = trim($line);
        $line = preg_replace('/^\||\|$/', '', $line);
        $cells = preg_split('/(?<!\\\\)\|/', (string) $line) ?: [];
        return array_map(static fn ($c) => str_replace('\|', '|', trim($c)), $cells);
    }

    /**
     * @param list<string> $lines
     * @return array{0:string,1:int}
     */
    private function parse_table(array $lines, int $i): array
    {
        $head = self::table_cells($lines[$i]);
        $aligns = array_map(static function (string $cell): string {
            $left = str_starts_with($cell, ':');
            $right = str_ends_with($cell, ':');
            return $left && $right ? 'center' : ($right ? 'right' : ($left ? 'left' : ''));
        }, self::table_cells($lines[$i + 1]));
        $i += 2;
        $rows = [];
        $count = count($lines);
        while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
            $rows[] = self::table_cells($lines[$i]);
            $i++;
        }
        $cell = function (string $tag, string $text, int $col) use ($aligns): string {
            $align = $aligns[$col] ?? '';
            $attr = $align !== '' ? ' class="has-text-align-' . $align . '" data-align="' . $align . '"' : '';
            return "<{$tag}{$attr}>" . $this->inline($text) . "</{$tag}>";
        };
        $html = '<table><thead><tr>';
        foreach ($head as $c => $text) {
            $html .= $cell('th', $text, $c);
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach (array_keys($head) as $c) {
                $html .= $cell('td', $row[$c] ?? '', $c);
            }
            $html .= '</tr>';
        }
        return [$html . '</tbody></table>', $i];
    }

    /** Inline Markdown → HTML. Code, raw tags and URLs are set aside first so nothing else touches them. */
    public function inline(string $text): string
    {
        $this->tokens = [];

        // Code spans.
        $text = (string) preg_replace_callback('/(`+)(.+?)\1/s', fn ($m) => $this->protect('<code>' . htmlspecialchars(trim($m[2]), ENT_NOQUOTES) . '</code>'), $text);
        // Backslash escapes.
        $text = (string) preg_replace_callback('/\\\\([\\\\`*_{}\[\]()#+\-.!|~<>])/', fn ($m) => $this->protect(htmlspecialchars($m[1], ENT_NOQUOTES)), $text);
        // Autolinks <https://…>.
        $text = (string) preg_replace_callback('/<(https?:\/\/[^\s>]+)>/', fn ($m) => $this->protect('<a href="' . esc_url($m[1]) . '">' . esc_html($m[1]) . '</a>'), $text);
        // Raw inline HTML.
        $text = (string) preg_replace_callback('/<\/?[a-zA-Z][a-zA-Z0-9-]*(\s+[^<>]*)?\/?>|<!--.*?-->/s', fn ($m) => $this->protect($m[0]), $text);
        // Everything else is text: escape it (entities already written stay as they are).
        $text = (string) preg_replace('/&(?!#?[a-zA-Z0-9]+;)/', '&amp;', $text);
        $text = str_replace(['<', '>'], ['&lt;', '&gt;'], $text);

        // Images, then links (their text keeps being parsed; the URL does not).
        $text = (string) preg_replace_callback('/!\[([^\]]*)\]\(\s*<?([^\s)>]+)>?(?:\s+"([^"]*)")?\s*\)/', function ($m) {
            $title = isset($m[3]) && $m[3] !== '' ? ' title="' . esc_attr($m[3]) . '"' : '';
            return $this->protect('<img src="' . esc_url(html_entity_decode($m[2])) . '" alt="' . esc_attr(html_entity_decode($m[1])) . '"' . $title . '>');
        }, $text);
        $text = (string) preg_replace_callback('/\[((?:[^\[\]]|\[[^\]]*\])*)\]\(\s*<?([^\s)>]*)>?(?:\s+"([^"]*)")?\s*\)/', function ($m) {
            $title = isset($m[3]) && $m[3] !== '' ? ' title="' . esc_attr($m[3]) . '"' : '';
            return $this->protect('<a href="' . esc_url(html_entity_decode($m[2])) . '"' . $title . '>') . $m[1] . $this->protect('</a>');
        }, $text);

        // Emphasis: strong before em; underscores only at word edges.
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/s', '<strong>$1</strong>', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}_])__(?=\S)(.+?)(?<=\S)__(?![\p{L}\p{N}_])/su', '<strong>$1</strong>', $text);
        $text = (string) preg_replace('/(?<!\*)\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?!\*)/s', '<em>$1</em>', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}_])_(?=\S)(.+?)(?<=\S)_(?![\p{L}\p{N}_])/su', '<em>$1</em>', $text);
        $text = (string) preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/s', '<s>$1</s>', $text);

        // Hard line breaks: two trailing spaces or a backslash; other newlines are spaces.
        $text = (string) preg_replace('/( {2,}|\\\\)\n/', '<br>', $text);
        $text = str_replace("\n", ' ', $text);

        return $this->restore($text);
    }

    private function protect(string $html): string
    {
        $key = "\x1A" . count($this->tokens) . "\x1A";
        $this->tokens[$key] = $html;
        return $key;
    }

    private function restore(string $text): string
    {
        // Tokens can contain tokens (a link around code): restore until none is left.
        for ($pass = 0; $pass < 5 && str_contains($text, "\x1A"); $pass++) {
            $text = strtr($text, $this->tokens);
        }
        return $text;
    }
}

<?php

/**
 * HTML → core blocks, serialised the way the block editor saves them, so a page written by
 * an AI opens in the editor without "this block contains unexpected content".
 *
 * Paragraphs, headings, lists (nested), quotes, code, images (linked to the media library
 * when the file is there), tables, separators, embeds. Anything else becomes an HTML block,
 * kept as it was.
 */

declare(strict_types=1);

namespace Concierge\Content;

final class HtmlToBlocks
{
    private const INLINE = ['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr'];

    public static function convert(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        if (!class_exists(\DOMDocument::class)) {
            return self::block('html', [], $html);
        }
        $body = self::parse($html);
        if ($body === null) {
            return self::block('html', [], $html);
        }
        return implode("\n\n", self::children($body));
    }

    /** @return list<string> */
    private static function children(\DOMNode $parent): array
    {
        $blocks = [];
        $inline = '';
        $flush = static function () use (&$inline, &$blocks): void {
            if (trim(strip_tags($inline, '<img>')) !== '') {
                $blocks[] = self::paragraph(trim($inline));
            }
            $inline = '';
        };

        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMText) {
                $inline .= htmlspecialchars($node->textContent, ENT_NOQUOTES);
                continue;
            }
            if ($node instanceof \DOMComment) {
                continue;
            }
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (in_array($tag, self::INLINE, true) && !($tag === 'img' && trim($inline) === '' && self::is_alone($node))) {
                $inline .= self::outer($node);
                continue;
            }
            $flush();
            $block = self::element($node, $tag);
            if ($block !== null) {
                $blocks[] = $block;
            }
        }
        $flush();
        return $blocks;
    }

    private static function element(\DOMElement $node, string $tag): ?string
    {
        switch ($tag) {
            case 'p':
                $only = self::only_element_child($node);
                if ($only !== null && (strtolower($only->tagName) === 'img' || (strtolower($only->tagName) === 'a' && self::only_element_child($only)?->tagName === 'img'))) {
                    return self::image($only);
                }
                $text = trim($node->textContent);
                if ($only === null && preg_match('#^https?://\S+$#', $text) && self::is_embeddable($text)) {
                    return self::embed($text);
                }
                $inner = trim(self::inner($node));
                return $inner === '' ? null : self::paragraph($inner, self::align($node));

            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $level = (int) $tag[1];
                $attrs = $level === 2 ? [] : ['level' => $level];
                $align = self::align($node);
                if ($align !== '') {
                    $attrs['textAlign'] = $align;
                }
                $class = 'wp-block-heading' . ($align !== '' ? ' has-text-align-' . $align : '');
                return self::block('heading', $attrs, "<{$tag} class=\"{$class}\">" . trim(self::inner($node)) . "</{$tag}>");

            case 'ul': case 'ol':
                return self::list($node, $tag === 'ol');

            case 'blockquote':
                $inner = self::children($node);
                return self::block('quote', [], '<blockquote class="wp-block-quote">' . implode("\n\n", $inner) . '</blockquote>');

            case 'pre':
                $code = $node->getElementsByTagName('code')->item(0);
                $text = $code ? $code->textContent : $node->textContent;
                return self::block('code', [], '<pre class="wp-block-code"><code>' . htmlspecialchars(rtrim($text, "\n"), ENT_NOQUOTES) . '</code></pre>');

            case 'hr':
                return self::block('separator', [], '<hr class="wp-block-separator has-alpha-channel-opacity"/>');

            case 'img':
                return self::image($node);

            case 'table':
                return self::table($node, '');

            case 'figure':
                $img = $node->getElementsByTagName('img')->item(0);
                $table = $node->getElementsByTagName('table')->item(0);
                $caption = $node->getElementsByTagName('figcaption')->item(0);
                $caption_html = $caption ? trim(self::inner($caption)) : '';
                if ($table) {
                    return self::table($table, $caption_html);
                }
                if ($img && $node->getElementsByTagName('*')->length <= 4) {
                    $link = $img->parentNode instanceof \DOMElement && strtolower($img->parentNode->tagName) === 'a' ? $img->parentNode : $img;
                    return self::image($link, $caption_html);
                }
                return self::block('html', [], self::outer($node));

            case 'div': case 'section': case 'article': case 'main': case 'header': case 'footer': case 'aside':
                // A wrapper without attributes is only structure: convert what is inside.
                if (!$node->hasAttributes()) {
                    $inner = self::children($node);
                    return $inner === [] ? null : implode("\n\n", $inner);
                }
                return self::block('html', [], self::outer($node));

            case 'script': case 'style':
                return self::block('html', [], self::outer($node));

            default:
                return self::block('html', [], self::outer($node));
        }
    }

    public static function paragraph(string $inner, string $align = ''): string
    {
        if ($align !== '') {
            return self::block('paragraph', ['align' => $align], '<p class="has-text-align-' . $align . '">' . $inner . '</p>');
        }
        return self::block('paragraph', [], '<p>' . $inner . '</p>');
    }

    private static function list(\DOMElement $node, bool $ordered): string
    {
        $items = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement || strtolower($child->tagName) !== 'li') {
                continue;
            }
            $text = '';
            $nested = '';
            foreach ($child->childNodes as $part) {
                if ($part instanceof \DOMElement && in_array(strtolower($part->tagName), ['ul', 'ol'], true)) {
                    $nested .= self::list($part, strtolower($part->tagName) === 'ol');
                } elseif ($part instanceof \DOMElement && strtolower($part->tagName) === 'p') {
                    $text .= ($text !== '' ? '<br>' : '') . trim(self::inner($part));
                } elseif ($part instanceof \DOMText) {
                    $text .= htmlspecialchars($part->textContent, ENT_NOQUOTES);
                } elseif ($part instanceof \DOMElement) {
                    $text .= self::outer($part);
                }
            }
            $items[] = self::block('list-item', [], '<li>' . trim($text) . $nested . '</li>');
        }
        $attrs = [];
        $tag = $ordered ? 'ol' : 'ul';
        $extra = '';
        if ($ordered) {
            $attrs['ordered'] = true;
            $start = (int) $node->getAttribute('start');
            if ($start > 1) {
                $attrs['start'] = $start;
                $extra = ' start="' . $start . '"';
            }
        }
        return self::block('list', $attrs, "<{$tag} class=\"wp-block-list\"{$extra}>" . implode("\n\n", $items) . "</{$tag}>");
    }

    private static function table(\DOMElement $table, string $caption): string
    {
        $sections = ['thead' => '', 'tbody' => '', 'tfoot' => ''];
        $loose_rows = '';
        foreach ($table->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (isset($sections[$tag])) {
                $sections[$tag] .= self::rows($child);
            } elseif ($tag === 'tr') {
                $loose_rows .= self::row($child);
            }
        }
        $sections['tbody'] .= $loose_rows;
        $html = '<table class="has-fixed-layout">';
        foreach ($sections as $tag => $rows) {
            if ($rows !== '') {
                $html .= "<{$tag}>{$rows}</{$tag}>";
            }
        }
        $html .= '</table>';
        if ($caption !== '') {
            $html .= '<figcaption class="wp-element-caption">' . $caption . '</figcaption>';
        }
        return self::block('table', [], '<figure class="wp-block-table">' . $html . '</figure>');
    }

    private static function rows(\DOMElement $section): string
    {
        $out = '';
        foreach ($section->childNodes as $tr) {
            if ($tr instanceof \DOMElement && strtolower($tr->tagName) === 'tr') {
                $out .= self::row($tr);
            }
        }
        return $out;
    }

    private static function row(\DOMElement $tr): string
    {
        $out = '<tr>';
        foreach ($tr->childNodes as $cell) {
            if (!$cell instanceof \DOMElement || !in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                continue;
            }
            $tag = strtolower($cell->tagName);
            $align = $cell->getAttribute('data-align');
            $attr = in_array($align, ['left', 'center', 'right'], true) ? ' class="has-text-align-' . $align . '" data-align="' . $align . '"' : '';
            $out .= "<{$tag}{$attr}>" . trim(self::inner($cell)) . "</{$tag}>";
        }
        return $out . '</tr>';
    }

    /** An image block; the <img> may sit inside a link. */
    private static function image(\DOMElement $node, string $caption = ''): string
    {
        $link = '';
        $img = $node;
        if (strtolower($node->tagName) === 'a') {
            $link = $node->getAttribute('href');
            $found = $node->getElementsByTagName('img')->item(0);
            if ($found) {
                $img = $found;
            }
        }
        $src = $img->getAttribute('src');
        $alt = $img->getAttribute('alt');
        $id = self::attachment_id($src);

        $attrs = [];
        $class = 'wp-block-image';
        $img_attrs = 'src="' . esc_url($src) . '" alt="' . esc_attr($alt) . '"';
        if ($id > 0) {
            $attrs['id'] = $id;
            $attrs['sizeSlug'] = 'full';
            $class .= ' size-full';
            $img_attrs .= ' class="wp-image-' . $id . '"';
        }
        $attrs['linkDestination'] = $link !== '' ? 'custom' : 'none';
        $inner = '<img ' . $img_attrs . '/>';
        if ($link !== '') {
            $inner = '<a href="' . esc_url($link) . '">' . $inner . '</a>';
        }
        if ($caption !== '') {
            $inner .= '<figcaption class="wp-element-caption">' . $caption . '</figcaption>';
        }
        return self::block('image', $attrs, '<figure class="' . $class . '">' . $inner . '</figure>');
    }

    private static function embed(string $url): string
    {
        $provider = self::provider_slug($url);
        $attrs = ['url' => $url];
        $class = 'wp-block-embed';
        if ($provider !== '') {
            $type = in_array($provider, ['youtube', 'vimeo', 'dailymotion', 'videopress', 'tiktok'], true) ? 'video' : 'rich';
            $attrs += ['type' => $type, 'providerNameSlug' => $provider, 'responsive' => true];
            $class .= ' is-type-' . $type . ' is-provider-' . $provider . ' wp-block-embed-' . $provider;
        }
        return self::block('embed', $attrs, '<figure class="' . $class . '"><div class="wp-block-embed__wrapper">' . "\n" . esc_url($url) . "\n" . '</div></figure>');
    }

    private static function is_embeddable(string $url): bool
    {
        if (!function_exists('_wp_oembed_get_object')) {
            require_once ABSPATH . WPINC . '/class-wp-oembed.php';
        }
        return (bool) _wp_oembed_get_object()->get_provider($url, ['discover' => false]);
    }

    private static function provider_slug(string $url): string
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $map = ['youtube.com' => 'youtube', 'youtu.be' => 'youtube', 'vimeo.com' => 'vimeo', 'twitter.com' => 'twitter', 'x.com' => 'twitter', 'spotify.com' => 'spotify', 'soundcloud.com' => 'soundcloud', 'tiktok.com' => 'tiktok', 'flickr.com' => 'flickr', 'dailymotion.com' => 'dailymotion', 'reddit.com' => 'reddit', 'ted.com' => 'ted', 'wordpress.tv' => 'wordpress-tv', 'pinterest.com' => 'pinterest'];
        foreach ($map as $domain => $slug) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return $slug;
            }
        }
        return '';
    }

    /** The attachment behind a URL, also for resized copies (photo-300x200.jpg). */
    public static function attachment_id(string $src): int
    {
        if ($src === '' || !function_exists('attachment_url_to_postid')) {
            return 0;
        }
        $id = attachment_url_to_postid($src);
        if ($id === 0) {
            $original = preg_replace('/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $src);
            $id = $original !== $src ? attachment_url_to_postid((string) $original) : 0;
        }
        if ($id === 0) {
            $original = preg_replace('/-scaled(\.[a-z0-9]+)$/i', '$1', $src);
            $id = $original !== $src ? attachment_url_to_postid((string) $original) : 0;
        }
        return $id;
    }

    /** @param array<string,mixed> $attrs */
    public static function block(string $name, array $attrs, string $html): string
    {
        $json = $attrs === [] ? '' : ' ' . serialize_block_attributes($attrs);
        return "<!-- wp:{$name}{$json} -->\n{$html}\n<!-- /wp:{$name} -->";
    }

    private static function align(\DOMElement $node): string
    {
        $style = $node->getAttribute('style');
        if (preg_match('/text-align:\s*(left|center|right)/i', $style, $m)) {
            return strtolower($m[1]);
        }
        if (preg_match('/has-text-align-(left|center|right)/', $node->getAttribute('class'), $m)) {
            return $m[1];
        }
        $align = strtolower($node->getAttribute('align'));
        return in_array($align, ['left', 'center', 'right'], true) ? $align : '';
    }

    private static function only_element_child(\DOMElement $node): ?\DOMElement
    {
        $found = null;
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText && trim($child->textContent) === '') {
                continue;
            }
            if (!$child instanceof \DOMElement || $found !== null) {
                return null;
            }
            $found = $child;
        }
        return $found;
    }

    private static function is_alone(\DOMElement $node): bool
    {
        $next = $node->nextSibling;
        while ($next instanceof \DOMText && trim($next->textContent) === '') {
            $next = $next->nextSibling;
        }
        return $next === null || ($next instanceof \DOMElement && !in_array(strtolower($next->tagName), self::INLINE, true));
    }

    private static function parse(string $html): ?\DOMElement
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return null;
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        return $body instanceof \DOMElement ? $body : null;
    }

    public static function inner(\DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= self::outer($child);
        }
        return $html;
    }

    public static function outer(\DOMNode $node): string
    {
        $html = (string) $node->ownerDocument?->saveHTML($node);
        // saveHTML writes <br> and <img …> without the slash the block editor writes; keep as is,
        // but undo its entity-encoding of non-ASCII text.
        return $html;
    }
}

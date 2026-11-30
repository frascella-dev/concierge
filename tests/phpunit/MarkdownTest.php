<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Content\Format;
use Concierge\Content\Markdown;
use Concierge\Content\MarkdownWriter;

final class MarkdownTest extends TestCase
{
    /** @return list<string> block names in order (top level) */
    private function names(string $markup): array
    {
        return array_values(array_filter(array_map(static fn ($b) => $b['blockName'], parse_blocks($markup))));
    }

    public function test_block_kinds(): void
    {
        $md = "# Title\n\nPara with [link](https://x.test/a_b) and `code_here`.\n\n- one\n- two\n\n1. first\n2. second\n\n> quote\n\n```js\nlet a = 1 < 2;\n```\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n---\n\n![alt](https://x.test/i.png)";
        $blocks = Markdown::to_blocks($md);
        $this->assertSame(['core/heading', 'core/paragraph', 'core/list', 'core/list', 'core/quote', 'core/code', 'core/table', 'core/separator', 'core/image'], $this->names($blocks));
        $this->assertStringContainsString('<h1 class="wp-block-heading">Title</h1>', $blocks);
        $this->assertStringContainsString('{"level":1}', $blocks);
        $this->assertStringContainsString('href="https://x.test/a_b"', $blocks);
        $this->assertStringContainsString('<code>code_here</code>', $blocks);
        $this->assertStringContainsString('let a = 1 &lt; 2;', $blocks);
        $this->assertStringContainsString('{"ordered":true}', $blocks);
    }

    public function test_inline_formatting(): void
    {
        $html = (new Markdown())->inline('**b** *i* ~~s~~ a_b_c __u__ \\*lit\\* <span class="x">raw</span> AT&T');
        $this->assertSame('<strong>b</strong> <em>i</em> <s>s</s> a_b_c <strong>u</strong> *lit* <span class="x">raw</span> AT&amp;T', $html);
    }

    public function test_nested_and_loose_lists(): void
    {
        $blocks = Markdown::to_blocks("- a\n  - a1\n  - a2\n- b");
        $tree = parse_blocks($blocks)[0];
        $this->assertSame('core/list', $tree['blockName']);
        $this->assertCount(2, $tree['innerBlocks']);
        $this->assertSame('core/list', $tree['innerBlocks'][0]['innerBlocks'][0]['blockName']);
    }

    public function test_block_markup_passes_through(): void
    {
        $cover = "<!-- wp:cover {\"dimRatio\":50} -->\n<div class=\"wp-block-cover\"><!-- wp:paragraph -->\n<p>In cover</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:cover -->";
        $md = "Before\n\n" . $cover . "\n\nAfter";
        $blocks = Markdown::to_blocks($md);
        $this->assertStringContainsString($cover, $blocks);
        $this->assertSame(['core/paragraph', 'core/cover', 'core/paragraph'], $this->names($blocks));
    }

    public function test_round_trip_keeps_rich_blocks(): void
    {
        $content = "<!-- wp:paragraph -->\n<p>Plain <strong>text</strong></p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph {\"textColor\":\"accent\"} -->\n<p class=\"has-accent-color has-text-color\">Coloured</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:latest-posts {\"postsToShow\":3} /-->";
        $md = MarkdownWriter::from_content($content);
        $this->assertStringStartsWith('Plain **text**', $md);
        $this->assertStringContainsString('<!-- wp:paragraph {"textColor":"accent"} -->', $md);
        $this->assertStringContainsString('<!-- wp:latest-posts {"postsToShow":3} /-->', $md);

        $back = Markdown::to_blocks($md);
        $this->assertSame(['core/paragraph', 'core/paragraph', 'core/latest-posts'], $this->names($back));
        $this->assertStringContainsString('has-accent-color', $back);
    }

    public function test_html_input(): void
    {
        $blocks = Format::input('<h3>Sub</h3><p>Text</p><ul><li>x</li></ul>', 'html');
        $this->assertSame(['core/heading', 'core/paragraph', 'core/list'], $this->names($blocks));
    }

    public function test_classic_html_to_markdown(): void
    {
        $md = MarkdownWriter::from_content("Line one\n\nLine <a href=\"https://x.test\">two</a>");
        $this->assertSame("Line one\n\nLine [two](https://x.test)", $md);
    }

    public function test_unicode_survives(): void
    {
        $blocks = Markdown::to_blocks('Perché è già così — “ok”');
        $this->assertStringContainsString('Perché è già così — “ok”', $blocks);
        $this->assertSame('Perché è già così — “ok”', MarkdownWriter::from_content($blocks));
    }

    public function test_auto_detection(): void
    {
        $this->assertSame('markdown', Format::detect('# Hi'));
        $this->assertSame('html', Format::detect('<p>Hi</p>'));
        $this->assertSame('blocks', Format::detect("<!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph -->"));
    }
}

<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Abilities\Registry;
use Concierge\Cli\Docs;

/**
 * docs/tools.md lists every tool loaded in this run (bin/docs rewrites it).
 *
 * @group integrations
 */
final class DocsTest extends TestCase
{
    public function test_reference_lists_every_tool(): void
    {
        $file = CONCIERGE_DIR . 'docs/tools.md';
        if (getenv('CONCIERGE_WRITE_DOCS')) {
            file_put_contents($file, Docs::markdown());
        }
        $docs = (string) file_get_contents($file);
        foreach (Registry::all() as $tool) {
            if (!$tool->third_party) {
                $this->assertStringContainsString('### `' . $tool->mcp_name() . '`', $docs, $tool->mcp_name() . ' is missing from docs/tools.md: run bin/docs.');
            }
        }
    }
}

<?php

/**
 * The server's `instructions`: how to work on this site, and the owner's own rules.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

use Concierge\Settings;

final class Instructions
{
    public static function build(): string
    {
        $name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $lines = [
            sprintf('You are connected to the WordPress site "%s" (%s) through Concierge, acting as a WordPress user with that user\'s permissions.', $name, home_url('/')),
            '- Call site_info first: it lists the post types, languages, theme, active integrations, your permissions and the site\'s rules.',
            '- Content tools accept Markdown or block markup and return Markdown unless you ask for another format. Edit long pages block by block (blocks_get, blocks_edit) rather than resending them whole.',
            '- Create drafts unless the person asks to publish. Ask before deleting anything or changing site-wide settings.',
            '- Every change is logged; change_revert undoes it.',
        ];
        if (Settings::get('draft_only')) {
            $lines[] = '- This site lets AI create drafts and pending revisions only: a person publishes.';
        }
        $brief = trim((string) Settings::get('brief'));
        if ($brief !== '') {
            $lines[] = '';
            $lines[] = 'The site owner\'s rules (follow them):';
            $lines[] = $brief;
        }
        /** The instructions sent to MCP clients. */
        return (string) apply_filters('concierge_instructions', implode("\n", $lines));
    }
}

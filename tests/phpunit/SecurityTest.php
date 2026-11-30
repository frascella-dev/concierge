<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Settings;

/**
 * Regression tests for the pre-1.0 security review: undo and the site's rules.
 */
final class SecurityTest extends TestCase
{
    public function test_undo_needs_the_scope_of_what_it_undoes(): void
    {
        $outcome = $this->call('settings_update', ['settings' => ['blogname' => 'Changed']]);
        $this->assertTrue($outcome->ok());
        // A connection that may only write content cannot put a site setting back.
        $this->assertSame('insufficient_scope', $this->error_code('change_revert', ['log_id' => $outcome->log_id], 0, ['content:read', 'content:write']));
        $this->assertSame('Changed', get_option('blogname'));
        $this->ok('change_revert', ['log_id' => $outcome->log_id], 0, ['content:write', 'site:manage']);
    }

    public function test_only_administrators_undo_other_peoples_changes(): void
    {
        $post = self::factory()->post->create(['post_author' => self::$author, 'post_title' => 'Mine', 'post_status' => 'draft']);
        $outcome = $this->call('content_update', ['id' => $post, 'title' => 'Edited by admin']);
        $this->assertSame('forbidden', $this->error_code('change_revert', ['change_id' => $outcome->changes[0]], self::$editor));
        $this->ok('change_revert', ['change_id' => $outcome->changes[0]]);
    }

    public function test_undo_respects_protected_and_drafts_only(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Home']);
        $outcome = $this->call('content_update', ['id' => $page, 'title' => 'Home v2']);
        Settings::update(['protected_posts' => [$page]]);
        $this->assertSame('concierge_protected', $this->error_code('change_revert', ['log_id' => $outcome->log_id]));
        Settings::update(['protected_posts' => [], 'draft_only' => true]);
        $this->assertSame('concierge_draft_only', $this->error_code('change_revert', ['log_id' => $outcome->log_id]));
    }

    public function test_drafts_only_covers_every_way_to_change_published_content(): void
    {
        $live = self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Live']);
        $other = self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Other']);
        Settings::update(['draft_only' => true]);
        $this->assertSame('concierge_draft_only', $this->error_code('content_meta_update', ['id' => $live, 'meta' => ['note' => 'x']]));
        $bulk = $this->ok('content_bulk', ['ids' => [$live, $other], 'action' => 'trash']);
        $this->assertCount(2, $bulk['failed']);
        $this->assertSame('publish', get_post_status($live));

        $trashed = self::factory()->post->create(['post_status' => 'publish']);
        wp_trash_post($trashed);
        $this->assertSame('concierge_draft_only', $this->error_code('content_restore', ['id' => $trashed]));
    }

    public function test_replies_wait_for_approval_in_drafts_only_mode(): void
    {
        $post = self::factory()->post->create();
        $comment = self::factory()->comment->create(['comment_post_ID' => $post, 'comment_approved' => 1]);
        Settings::update(['draft_only' => true]);
        $reply = $this->ok('comment_reply', ['comment_id' => $comment, 'content' => 'Thanks']);
        $this->assertSame('pending', $reply['status']);
    }

    public function test_internal_errors_are_not_shown_to_the_client(): void
    {
        add_filter('concierge_post_full', static function (): array {
            throw new \RuntimeException('SELECT secret FROM /var/www/private');
        });
        $post = self::factory()->post->create();
        $outcome = $this->call('content_get', ['id' => $post]);
        $this->assertFalse($outcome->ok());
        $this->assertStringNotContainsString('/var/www', $outcome->error()->get_error_message());
        $this->assertSame('tool_exception', $outcome->error()->get_error_code());
    }
}

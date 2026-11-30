<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Settings;

final class ContentTest extends TestCase
{
    public function test_create_from_markdown_stores_blocks(): void
    {
        $result = $this->ok('content_create', [
            'title' => 'Markdown post',
            'content' => "Intro **bold**.\n\n## Part\n\n- a\n- b",
            'terms' => ['category' => ['Fresh category'], 'post_tag' => ['one', 'two']],
        ]);
        $post = get_post($result['id']);
        $this->assertSame('draft', $post->post_status);
        $this->assertStringContainsString('<!-- wp:heading -->', $post->post_content);
        $this->assertStringContainsString('<strong>bold</strong>', $post->post_content);
        $this->assertSame(['Fresh category'], $result['terms']['category']);
        $this->assertCount(2, $result['terms']['post_tag']);
    }

    public function test_get_returns_markdown_by_default(): void
    {
        $id = self::factory()->post->create(['post_content' => "<!-- wp:paragraph -->\n<p>Hi <em>there</em></p>\n<!-- /wp:paragraph -->"]);
        $result = $this->ok('content_get', ['id' => $id]);
        $this->assertSame('Hi *there*', $result['content']);
        $blocks = $this->ok('content_get', ['id' => $id, 'format' => 'blocks']);
        $this->assertStringContainsString('<!-- wp:paragraph -->', $blocks['content']);
    }

    public function test_update_is_partial_and_can_append(): void
    {
        $id = self::factory()->post->create(['post_title' => 'Keep me', 'post_content' => "<!-- wp:paragraph -->\n<p>First</p>\n<!-- /wp:paragraph -->"]);
        $this->ok('content_update', ['id' => $id, 'content' => 'Second', 'content_mode' => 'append']);
        $post = get_post($id);
        $this->assertSame('Keep me', $post->post_title);
        $this->assertStringContainsString('First', $post->post_content);
        $this->assertStringContainsString('<p>Second</p>', $post->post_content);
    }

    public function test_author_cannot_edit_others_or_publish_pages(): void
    {
        $other = self::factory()->post->create(['post_author' => self::$editor]);
        $this->assertSame('concierge_forbidden', $this->error_code('content_update', ['id' => $other, 'title' => 'x'], self::$author));
        $this->assertSame('forbidden', $this->error_code('content_create', ['type' => 'page', 'title' => 'x', 'status' => 'publish'], self::$author));
    }

    public function test_subscriber_is_not_allowed_to_connect(): void
    {
        $this->assertSame('concierge_role_not_allowed', $this->error_code('content_list', [], self::$subscriber));
    }

    public function test_delete_trashes_and_restore_brings_back(): void
    {
        $id = self::factory()->post->create(['post_status' => 'publish']);
        $result = $this->ok('content_delete', ['id' => $id]);
        $this->assertFalse($result['permanent']);
        $this->assertSame('trash', get_post_status($id));
        $this->ok('content_restore', ['id' => $id]);
        $this->assertNotSame('trash', get_post_status($id));
    }

    public function test_protected_content_is_refused(): void
    {
        $id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Legal']);
        Settings::update(['protected_posts' => [$id]]);
        $this->assertSame('concierge_protected', $this->error_code('content_update', ['id' => $id, 'title' => 'Changed']));
        $this->assertSame('concierge_protected', $this->error_code('content_delete', ['id' => $id]));
        $this->assertSame('Legal', get_the_title($id));
    }

    public function test_draft_only_coerces_status_and_proposes_changes(): void
    {
        Settings::update(['draft_only' => true]);
        $created = $this->ok('content_create', ['title' => 'Wants publishing', 'status' => 'publish']);
        $this->assertSame('draft', $created['status']);
        $this->assertNotEmpty($created['notices']);

        $live = self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Live', 'post_content' => 'Old']);
        $proposal = $this->ok('content_update', ['id' => $live, 'content' => 'New text']);
        $this->assertSame($live, $proposal['proposal_of']);
        $this->assertNotSame($live, $proposal['id']);
        $this->assertSame('Old', get_post($live)->post_content);
        $this->assertStringContainsString('New text', get_post($proposal['id'])->post_content);

        // A second edit goes to the same proposal.
        $again = $this->ok('content_update', ['id' => $live, 'title' => 'Live v2']);
        $this->assertSame($proposal['id'], $again['id']);

        wp_set_current_user(self::$admin);
        $applied = \Concierge\Content\Proposals::apply($proposal['id']);
        $this->assertIsArray($applied);
        $this->assertStringContainsString('New text', get_post($live)->post_content);
        $this->assertSame('Live v2', get_the_title($live));
        $this->assertNull(get_post($proposal['id']));
    }

    public function test_bulk_respects_limit(): void
    {
        Settings::update(['bulk_limit' => 2]);
        $ids = self::factory()->post->create_many(3);
        $this->assertSame('too_many', $this->error_code('content_bulk', ['ids' => $ids, 'action' => 'status', 'status' => 'draft']));
        $result = $this->ok('content_bulk', ['ids' => array_slice($ids, 0, 2), 'action' => 'terms', 'terms' => ['post_tag' => ['bulk']]]);
        $this->assertCount(2, $result['done']);
        $this->assertTrue(has_term('bulk', 'post_tag', $ids[0]));
    }

    public function test_meta_hides_secrets_and_private_fields(): void
    {
        $id = self::factory()->post->create();
        update_post_meta($id, 'subtitle', 'Visible');
        update_post_meta($id, 'stripe_api_key', 'sk_live_123');
        update_post_meta($id, '_private_thing', 'x');
        $meta = $this->ok('content_meta_get', ['id' => $id])['meta'];
        $this->assertSame('Visible', $meta['subtitle']);
        $this->assertArrayNotHasKey('stripe_api_key', $meta);
        $this->assertArrayNotHasKey('_private_thing', $meta);
        $this->assertSame('meta_protected', $this->error_code('content_meta_update', ['id' => $id, 'meta' => ['_private_thing' => 'y']]));
        $this->ok('content_meta_update', ['id' => $id, 'meta' => ['subtitle' => 'Changed', 'new_field' => 'ok']]);
        $this->assertSame('Changed', get_post_meta($id, 'subtitle', true));
    }

    public function test_revert_restores_the_previous_version(): void
    {
        $id = self::factory()->post->create(['post_title' => 'Original', 'post_content' => 'Original body']);
        $outcome = $this->call('content_update', ['id' => $id, 'title' => 'Edited', 'content' => 'Edited body']);
        $this->assertNotEmpty($outcome->changes);
        $this->assertSame('Edited', get_the_title($id));

        $this->ok('change_revert', ['change_id' => $outcome->changes[0]]);
        $this->assertSame('Original', get_the_title($id));
        $this->assertSame('Original body', get_post($id)->post_content);
        $this->assertSame('already_reverted', $this->error_code('change_revert', ['change_id' => $outcome->changes[0]]));
    }

    public function test_revert_refuses_when_changed_since_unless_forced(): void
    {
        $id = self::factory()->post->create(['post_title' => 'A']);
        $outcome = $this->call('content_update', ['id' => $id, 'title' => 'B']);
        wp_update_post(['ID' => $id, 'post_title' => 'C by a person']);
        $this->assertSame('changed_since', $this->error_code('change_revert', ['change_id' => $outcome->changes[0]]));
        $this->ok('change_revert', ['change_id' => $outcome->changes[0], 'force' => true]);
        $this->assertSame('A', get_the_title($id));
    }

    public function test_revert_of_a_creation_trashes_it(): void
    {
        $outcome = $this->call('content_create', ['title' => 'Mistake']);
        $id = $outcome->result['id'];
        $this->ok('change_revert', ['log_id' => $outcome->log_id]);
        $this->assertSame('trash', get_post_status($id));
    }

    public function test_everything_is_logged(): void
    {
        $this->call('content_list', []);
        $this->call('content_get', ['id' => 999999]);
        $log = $this->ok('activity_list', ['per_page' => 5]);
        $this->assertSame('content_get', $log['items'][0]['tool']);
        $this->assertSame('error', $log['items'][0]['status']);
        $this->assertSame('content_list', $log['items'][1]['tool']);
        $this->assertSame('ok', $log['items'][1]['status']);
    }

    public function test_kill_switch_and_disabled_tools(): void
    {
        Settings::update(['disabled_tools' => ['content-list']]);
        $this->assertSame('concierge_tool_disabled', $this->error_code('content_list'));
        Settings::update(['disabled_tools' => [], 'enabled' => false]);
        $this->assertSame('concierge_paused', $this->error_code('content_list'));
    }

    public function test_search_and_fetch_shapes(): void
    {
        $id = self::factory()->post->create(['post_title' => 'Unique zebra', 'post_content' => 'Stripes']);
        $found = $this->ok('search', ['query' => 'zebra']);
        $this->assertSame((string) $id, $found['results'][0]['id']);
        $doc = $this->ok('fetch', ['id' => (string) $id]);
        $this->assertSame('Unique zebra', $doc['title']);
        $this->assertStringContainsString('Stripes', $doc['text']);
    }
}

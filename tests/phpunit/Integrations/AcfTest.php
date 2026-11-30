<?php

declare(strict_types=1);

namespace Concierge\Tests;

/**
 * @group integrations
 */
final class AcfTest extends TestCase
{
    public function set_up(): void
    {
        parent::set_up();
        if (!function_exists('acf_add_local_field_group')) {
            $this->markTestSkipped('ACF is not loaded (bin/test-integrations).');
        }
        acf_add_local_field_group([
            'key' => 'group_concierge_test',
            'title' => 'Book details',
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'fields' => [
                ['key' => 'field_subtitle', 'name' => 'subtitle', 'label' => 'Subtitle', 'type' => 'text', 'required' => 1],
                ['key' => 'field_pages', 'name' => 'pages', 'label' => 'Pages', 'type' => 'number', 'min' => 1, 'max' => 2000],
                ['key' => 'field_format', 'name' => 'format', 'label' => 'Format', 'type' => 'select', 'choices' => ['paper' => 'Paperback', 'hard' => 'Hardcover']],
                ['key' => 'field_details', 'name' => 'details', 'label' => 'Details', 'type' => 'group', 'sub_fields' => [
                    ['key' => 'field_isbn', 'name' => 'isbn', 'label' => 'ISBN', 'type' => 'text'],
                    ['key' => 'field_year', 'name' => 'year', 'label' => 'Year', 'type' => 'number'],
                ]],
            ],
        ]);
    }

    public function test_groups_describe_fields(): void
    {
        $post = self::factory()->post->create();
        $groups = $this->ok('acf_field_groups', ['post_id' => $post])['groups'];
        $this->assertSame('Book details', $groups[0]['title']);
        $fields = array_column($groups[0]['fields'], null, 'name');
        $this->assertSame(['paper' => 'Paperback', 'hard' => 'Hardcover'], $fields['format']['choices']);
        $this->assertSame('isbn', $fields['details']['sub_fields'][0]['name']);
    }

    public function test_update_validates_and_round_trips(): void
    {
        $post = self::factory()->post->create(['post_status' => 'draft']);
        $result = $this->ok('acf_fields_update', ['post_id' => $post, 'values' => [
            'subtitle' => 'A novel',
            'pages' => 320,
            'format' => 'hard',
            'details' => ['isbn' => '978-0', 'year' => 1999],
        ]]);
        $this->assertSame(['subtitle', 'pages', 'format', 'details'], $result['updated']);
        $this->assertSame('A novel', get_field('subtitle', $post));
        $this->assertSame('978-0', get_field('details', $post)['isbn']);

        $read = $this->ok('acf_fields_get', ['post_id' => $post])['fields'];
        $this->assertSame('978-0', $read['details']['value']['isbn']);
        $this->assertEquals(1999, $read['details']['value']['year']);

        $error = $this->call('acf_fields_update', ['post_id' => $post, 'values' => ['format' => 'scroll', 'pages' => 9999, 'nope' => 1]]);
        $this->assertFalse($error->ok());
        $message = $error->error()->get_error_message();
        $this->assertStringContainsString('scroll', $message);
        $this->assertStringContainsString('nope', $message);
        $this->assertSame('hard', get_field('format', $post), 'nothing saved when one value fails');
    }

    public function test_undo_and_content_get_section(): void
    {
        $post = self::factory()->post->create(['post_status' => 'draft']);
        update_field('field_subtitle', 'Old', $post);
        $outcome = $this->call('acf_fields_update', ['post_id' => $post, 'values' => ['subtitle' => 'New']]);
        $this->assertTrue($outcome->ok());
        $full = $this->ok('content_get', ['id' => $post, 'include' => ['acf']]);
        $this->assertSame('New', $full['acf']['subtitle']['value']);
        $this->ok('change_revert', ['log_id' => $outcome->log_id]);
        $this->assertSame('Old', get_field('subtitle', $post));
    }

    public function test_published_posts_in_draft_only_mode(): void
    {
        $post = self::factory()->post->create(['post_status' => 'publish']);
        \Concierge\Settings::update(['draft_only' => true]);
        $this->assertSame('concierge_draft_only', $this->error_code('acf_fields_update', ['post_id' => $post, 'values' => ['subtitle' => 'x']]));
    }
}

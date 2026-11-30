<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Integrations\Seo;
use Concierge\Settings;

/**
 * SEO with Yoast SEO or Rank Math (+ redirects with Rank Math's module or Redirection).
 * Runs in both passes of bin/test-integrations.
 *
 * @group integrations
 */
final class SeoTest extends TestCase
{
    private static bool $redirection_tables = false;

    public function set_up(): void
    {
        parent::set_up();
        if (Seo::provider() === null) {
            $this->markTestSkipped('Needs Yoast SEO or Rank Math (bin/test-integrations).');
        }
    }

    private function yoast(): bool
    {
        return Seo::provider() === 'yoast';
    }

    public function test_post_fields_round_trip_and_undo(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Garden tips', 'post_content' => '<p>Hello</p>']);
        $result = $this->ok('seo_update', [
            'id' => $post,
            'title' => 'Garden tips for spring',
            'description' => 'Useful garden advice for the first warm weeks: what to sow, what to prune and when to water.',
            'focus_keyword' => 'garden',
            'canonical' => 'https://example.org/garden',
            'noindex' => true,
            'nofollow' => true,
            'og_title' => 'Open graph title',
            'twitter_title' => 'Twitter title',
            'cornerstone' => true,
        ]);
        $seo = $result['seo'];
        $this->assertSame(Seo::provider(), $seo['provider']);
        $this->assertSame('Garden tips for spring', $seo['title']);
        $this->assertSame('garden', $seo['focus_keyword']);
        $this->assertSame('https://example.org/garden', $seo['canonical']);
        $this->assertTrue($seo['noindex']);
        $this->assertTrue($seo['nofollow']);
        $this->assertTrue($seo['cornerstone']);
        $this->assertSame('Open graph title', $seo['og_title']);
        $this->assertSame('Twitter title', $seo['twitter_title']);
        $this->assertStringContainsString('Garden tips for spring', (string) $seo['effective']['title']);
        $this->assertContains('title', $result['changed']);

        // Stored where the plugin itself reads it.
        if ($this->yoast()) {
            $this->assertSame('1', get_post_meta($post, '_yoast_wpseo_meta-robots-noindex', true));
            $this->assertSame('Garden tips for spring', get_post_meta($post, '_yoast_wpseo_title', true));
        } else {
            $this->assertContains('noindex', (array) get_post_meta($post, 'rank_math_robots', true));
            $this->assertSame('on', get_post_meta($post, 'rank_math_pillar_content', true));
            $this->assertSame('off', get_post_meta($post, 'rank_math_twitter_use_facebook', true));
        }

        $outcome = $this->call('seo_update', ['id' => $post, 'title' => 'Changed again', 'noindex' => false]);
        $this->assertTrue($outcome->ok());
        $this->assertFalse($this->ok('seo_get', ['id' => $post])['noindex']);
        $this->ok('change_revert', ['change_id' => $outcome->changes[0]]);
        $back = $this->ok('seo_get', ['id' => $post]);
        $this->assertSame('Garden tips for spring', $back['title']);
        $this->assertTrue($back['noindex']);

        // null goes back to the defaults.
        $this->ok('seo_update', ['id' => $post, 'title' => null, 'noindex' => null, 'cornerstone' => false]);
        $reset = $this->ok('seo_get', ['id' => $post]);
        $this->assertNull($reset['title']);
        $this->assertNull($reset['noindex']);
        $this->assertFalse($reset['cornerstone']);
        $this->assertStringContainsString('Garden tips', (string) $reset['effective']['title']);
    }

    public function test_keywords_and_warnings(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Spring flowers']);
        $result = $this->ok('seo_update', ['id' => $post, 'focus_keyword' => 'roses', 'extra_keywords' => ['tulips'], 'description' => 'Too short']);
        $this->assertSame('roses', $result['seo']['focus_keyword']);
        $joined = implode(' ', $result['warnings']);
        $this->assertStringContainsString('short', $joined);
        if ($this->yoast()) {
            $this->assertStringContainsString('Premium', $joined);
        } else {
            $this->assertSame(['tulips'], $result['seo']['extra_keywords']);
            $this->assertSame('roses,tulips', get_post_meta($post, 'rank_math_focus_keyword', true));
            // Changing the main keyword keeps the others.
            $this->ok('seo_update', ['id' => $post, 'focus_keyword' => 'lilies']);
            $this->assertSame('lilies,tulips', get_post_meta($post, 'rank_math_focus_keyword', true));
        }
        $title = $this->ok('seo_update', ['id' => $post, 'title' => str_repeat('Very long title ', 6)]);
        $this->assertStringContainsString('characters', implode(' ', $title['warnings']));
    }

    public function test_term_fields_and_undo(): void
    {
        $term = self::factory()->category->create(['name' => 'Roses']);
        $this->ok('seo_update', ['term_id' => $term, 'title' => 'All about roses', 'description' => 'Everything about growing and pruning roses.', 'noindex' => true]);
        $seo = $this->ok('seo_get', ['term_id' => $term]);
        $this->assertSame('term', $seo['kind']);
        $this->assertSame('All about roses', $seo['title']);
        $this->assertTrue($seo['noindex']);
        if ($this->yoast()) {
            $option = get_option('wpseo_taxonomy_meta');
            $this->assertSame('All about roses', $option['category'][$term]['wpseo_title']);
            $this->assertSame('noindex', $option['category'][$term]['wpseo_noindex']);
        } else {
            $this->assertSame('All about roses', get_term_meta($term, 'rank_math_title', true));
        }

        $outcome = $this->call('seo_update', ['term_id' => $term, 'title' => 'Other title']);
        $this->assertTrue($outcome->ok());
        $this->ok('change_revert', ['change_id' => $outcome->changes[0]]);
        $this->assertSame('All about roses', $this->ok('seo_get', ['term_id' => $term])['title']);

        // Editors may edit categories; authors may not.
        $this->assertSame('concierge_forbidden', $this->error_code('seo_update', ['term_id' => $term, 'title' => 'x'], self::$author));
    }

    public function test_primary_category_must_be_assigned(): void
    {
        $assigned = self::factory()->category->create(['name' => 'Assigned']);
        $other = self::factory()->category->create(['name' => 'Other']);
        $post = self::factory()->post->create(['post_category' => [$assigned]]);
        $seo = $this->ok('seo_update', ['id' => $post, 'primary_category' => $assigned])['seo'];
        $this->assertSame($assigned, $seo['primary_category']['id']);
        $this->assertSame('category', $seo['primary_category']['taxonomy']);
        $this->assertSame('term_not_assigned', $this->error_code('seo_update', ['id' => $post, 'primary_category' => $other]));
    }

    public function test_validation_and_protection(): void
    {
        $post = self::factory()->post->create();
        $this->assertSame('invalid_canonical', $this->error_code('seo_update', ['id' => $post, 'canonical' => 'not a url']));
        $this->assertSame('missing_target', $this->error_code('seo_get', []));
        $this->assertSame('not_found', $this->error_code('seo_get', ['id' => 999999]));
        Settings::update(['protected_posts' => [$post]]);
        $this->assertSame('concierge_protected', $this->error_code('seo_update', ['id' => $post, 'title' => 'Nope']));
        // Reading stays possible.
        $this->assertSame($post, $this->ok('seo_get', ['id' => $post])['id']);
    }

    public function test_several_posts_at_once(): void
    {
        $a = self::factory()->post->create();
        $b = self::factory()->post->create();
        $result = $this->ok('seo_get', ['ids' => [$a, $b, 999999]]);
        $this->assertSame([$a, $b], array_column($result['items'], 'id'));
        $this->assertSame(999999, $result['errors'][0]['id']);
    }

    public function test_content_get_includes_seo(): void
    {
        $post = self::factory()->post->create();
        $this->ok('seo_update', ['id' => $post, 'description' => 'A description that is long enough to be a reasonable meta description for tests.']);
        $content = $this->ok('content_get', ['id' => $post, 'include' => ['seo']]);
        $this->assertSame(Seo::provider(), $content['seo']['provider']);
        $this->assertStringContainsString('reasonable meta description', (string) $content['seo']['description']);
    }

    public function test_audit_one_item(): void
    {
        $content = "<!-- wp:heading {\"level\":1} -->\n<h1 class=\"wp-block-heading\">Big title</h1>\n<!-- /wp:heading -->\n"
            . "<p>Roses are lovely. Grow roses in spring.</p>\n<h2>Roses care</h2>\n<h4>Deeper</h4>\n"
            . '<p><img src="a.jpg"><img src="b.jpg" alt="A rose"></p><p><a href="/about">About</a> <a href="https://wordpress.org">WordPress</a> <a href="#top">Top</a></p>';
        $post = self::factory()->post->create(['post_title' => 'Growing roses', 'post_name' => 'growing-roses', 'post_content' => $content, 'post_status' => 'publish']);
        $audit = $this->ok('seo_audit', ['id' => $post, 'keyword' => 'roses']);
        $checks = array_column($audit['checks'], 'status', 'id');
        $this->assertSame('problem', $checks['h1']);
        $this->assertSame('improve', $checks['heading_order']);
        $this->assertSame('problem', $checks['images_alt']);
        $this->assertSame('good', $checks['keyword_in_title']);
        $this->assertSame('good', $checks['keyword_in_slug']);
        $this->assertSame('good', $checks['keyword_in_subheadings']);
        $this->assertSame('problem', $checks['description']);
        $this->assertSame(2, $audit['stats']['images']);
        $this->assertSame(1, $audit['stats']['images_without_alt']);
        $this->assertSame(1, $audit['stats']['internal_links']);
        $this->assertSame(1, $audit['stats']['external_links']);
        $this->assertGreaterThan(0, $audit['score']);
    }

    public function test_audit_site_finds_duplicates_and_gaps(): void
    {
        $a = self::factory()->post->create(['post_title' => 'Same title', 'post_status' => 'publish']);
        $b = self::factory()->post->create(['post_title' => 'Same title', 'post_status' => 'publish']);
        $result = $this->ok('seo_audit', ['post_type' => ['post'], 'limit' => 20]);
        $this->assertGreaterThanOrEqual(2, $result['scanned']);
        $duplicates = array_merge(...array_column($result['issues']['duplicate_titles'], 'ids'));
        $this->assertContains($a, $duplicates);
        $this->assertContains($b, $duplicates);
        $this->assertContains($a, array_column($result['issues']['missing_description'], 'id'));
        $this->assertContains($a, array_column($result['issues']['thin_content'], 'id'));
        $this->assertSame('invalid_post_type', $this->error_code('seo_audit', ['post_type' => ['nonexistent']]));
    }

    public function test_sitemap_info(): void
    {
        $info = $this->ok('sitemap_info');
        $this->assertArrayHasKey('url', $info);
        $this->assertArrayHasKey('search_engines_allowed', $info);
        if ($info['enabled']) {
            $this->assertContains('post', $info['post_types']);
        }
    }

    public function test_redirects_create_list_delete_and_undo(): void
    {
        $provider = Seo::redirects_provider();
        if ($provider === null) {
            $this->markTestSkipped('No redirect manager in this pass.');
        }
        if ($provider === 'redirection') {
            $this->install_redirection();
        }
        $created = $this->ok('redirect_create', ['source' => '/old-page', 'target' => '/new-page']);
        $this->assertSame($provider, $created['provider']);
        $this->assertSame(301, $created['code']);
        $id = $created['id'];

        $list = $this->ok('redirects_list', ['search' => 'old-page']);
        $this->assertContains($id, array_column($list['items'], 'id'));

        $gone = $this->ok('redirect_create', ['source' => '/removed-for-good', 'code' => 410]);
        $this->assertSame(410, $gone['code']);
        $this->assertSame('redirect_loop', $this->error_code('redirect_create', ['source' => '/same', 'target' => '/same']));
        $this->assertSame('invalid_source', $this->error_code('redirect_create', ['source' => 'https://elsewhere.example/x', 'target' => '/y']));

        $deleted = $this->call('redirect_delete', ['id' => $id]);
        $this->assertTrue($deleted->ok(), (string) $deleted->error()?->get_error_message());
        $this->assertNotContains($id, array_column($this->ok('redirects_list', ['search' => 'old-page'])['items'], 'id'));

        // Undoing the delete brings the redirect back (with a new id).
        $this->ok('change_revert', ['change_id' => $deleted->changes[0]]);
        $again = $this->ok('redirects_list', ['search' => 'old-page'])['items'];
        $this->assertCount(1, $again);
        $this->assertStringContainsString('new-page', $again[0]['target']);

        // Undoing a creation removes it.
        $made = $this->call('redirect_create', ['source' => '/temporary', 'target' => '/elsewhere', 'code' => 302]);
        $this->ok('change_revert', ['change_id' => $made->changes[0]]);
        $this->assertSame([], $this->ok('redirects_list', ['search' => 'temporary'])['items']);

        $this->assertSame('concierge_forbidden', $this->error_code('redirect_create', ['source' => '/a', 'target' => '/b'], self::$editor));
    }

    /** The Redirection plugin's tables, as its installer makes them (temporary tables in tests). */
    private function install_redirection(): void
    {
        global $wpdb;
        $installer = new \Redirection\Database\Schema\Latest();
        if (!self::$redirection_tables) {
            $installer->create_tables($wpdb);
            self::$redirection_tables = true;
        }
        $installer->create_groups($wpdb);
        red_set_options(['database' => REDIRECTION_DB_VERSION]);
    }
}

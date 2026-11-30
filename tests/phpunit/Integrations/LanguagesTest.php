<?php

declare(strict_types=1);

namespace Concierge\Tests;

/**
 * @group integrations
 */
final class LanguagesTest extends TestCase
{
    public static function wpSetUpBeforeClass(\WP_UnitTest_Factory $factory): void
    {
        parent::wpSetUpBeforeClass($factory);
        if (!function_exists('PLL') || !isset($GLOBALS['polylang'])) {
            return;
        }
        foreach ([['locale' => 'en_US', 'slug' => 'en'], ['locale' => 'it_IT', 'slug' => 'it'], ['locale' => 'fr_FR', 'slug' => 'fr']] as $lang) {
            PLL()->model->languages->add($lang + ['no_default_cat' => true]);
        }
        PLL()->model->languages->clean_cache();
    }

    public function set_up(): void
    {
        parent::set_up();
        if (!function_exists('pll_languages_list') || !isset($GLOBALS['polylang'])) {
            $this->markTestSkipped('Polylang is not loaded (bin/test-integrations).');
        }
        PLL()->model->languages->clean_cache();
    }

    public function test_languages_list(): void
    {
        $list = $this->ok('languages_list');
        $this->assertSame('polylang', $list['provider']);
        $this->assertSame(['en', 'it', 'fr'], array_column($list['languages'], 'code'));
        $this->assertTrue($list['languages'][0]['default']);
    }

    public function test_translation_with_terms_and_parent(): void
    {
        $cat_en = self::factory()->category->create(['name' => 'Recipes']);
        pll_set_term_language($cat_en, 'en');
        $created_term = $this->ok('term_translation_create', ['term_id' => $cat_en, 'language' => 'it', 'name' => 'Ricette']);
        $this->assertSame('it', $created_term['language']);
        $this->assertSame($cat_en, pll_get_term($created_term['id'], 'en'));

        $tag_en = self::factory()->tag->create(['name' => 'Quick']);
        pll_set_term_language($tag_en, 'en');

        $parent = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Kitchen']);
        pll_set_post_language($parent, 'en');
        $parent_it = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Cucina']);
        pll_set_post_language($parent_it, 'it');
        pll_save_post_translations(['en' => $parent, 'it' => $parent_it]);

        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Pasta', 'post_parent' => $parent]);
        pll_set_post_language($page, 'en');
        $post = self::factory()->post->create(['post_title' => 'Carbonara', 'post_category' => [$cat_en], 'tags_input' => [$tag_en]]);
        pll_set_post_language($post, 'en');

        $result = $this->ok('translation_create', ['post_id' => $post, 'language' => 'it', 'title' => 'Carbonara (IT)', 'content' => "La **vera** ricetta."]);
        $id = $result['post']['id'];
        $this->assertSame('it', pll_get_post_language($id));
        $this->assertSame($post, pll_get_post($id, 'en'));
        $this->assertSame('draft', get_post_status($id));
        $this->assertStringContainsString('<strong>vera</strong>', get_post($id)->post_content);
        $this->assertSame([$created_term['id']], wp_get_post_categories($id));
        $this->assertSame(['Quick'], array_column($result['untranslated_terms'], 'name'));

        $page_it = $this->ok('translation_create', ['post_id' => $page, 'language' => 'it'])['post']['id'];
        $this->assertSame($parent_it, (int) get_post($page_it)->post_parent);

        $this->assertSame('already_translated', $this->error_code('translation_create', ['post_id' => $post, 'language' => 'it']));
        $this->assertSame('invalid_language', $this->error_code('translation_create', ['post_id' => $post, 'language' => 'xx']));

        $translations = $this->ok('translations_get', ['post_id' => $post]);
        $this->assertSame('en', $translations['language']);
        $this->assertSame(['fr'], $translations['missing']);

        $full = $this->ok('content_get', ['id' => $post, 'include' => ['translations']]);
        $this->assertSame($id, $full['translations']['it']);
    }

    public function test_language_set_and_undo(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Untagged']);
        pll_set_post_language($post, 'en');
        $outcome = $this->call('language_set', ['post_id' => $post, 'language' => 'fr']);
        $this->assertTrue($outcome->ok());
        $this->assertSame('fr', pll_get_post_language($post));
        $this->ok('change_revert', ['log_id' => $outcome->log_id]);
        $this->assertSame('en', pll_get_post_language($post));
    }
}

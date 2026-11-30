<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Integrations\Elementor;
use Concierge\Settings;

/**
 * @group integrations
 */
final class ElementorTest extends TestCase
{
    public function set_up(): void
    {
        parent::set_up();
        if (!defined('ELEMENTOR_VERSION')) {
            $this->markTestSkipped('Elementor is not loaded (bin/test-integrations).');
        }
        // Elementor creates its kit on activation; the test database starts without one.
        $kit = (int) get_option('elementor_active_kit');
        if (!$kit || !get_post($kit)) {
            delete_option('elementor_active_kit');
            \Elementor\Core\Kits\Manager::create_default_kit();
        }
    }

    /** A published page: one section, one column, a heading and a text. */
    private function page(string $status = 'publish'): int
    {
        $data = [[
            'id' => 'sec1', 'elType' => 'section', 'settings' => [], 'isInner' => false, 'elements' => [[
                'id' => 'col1', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'isInner' => false, 'elements' => [
                    ['id' => 'head1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Welcome', 'header_size' => 'h2'], 'elements' => []],
                    ['id' => 'text1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => ['editor' => '<p>Hello there</p>'], 'elements' => []],
                ],
            ]],
        ]];
        $id = self::factory()->post->create(['post_type' => 'page', 'post_status' => $status, 'post_title' => 'Landing']);
        update_post_meta($id, Elementor::MODE, 'builder');
        update_post_meta($id, Elementor::DATA, wp_slash((string) wp_json_encode($data)));
        update_post_meta($id, Elementor::TYPE, 'wp-page');
        return $id;
    }

    /** @return list<string> the ids of a tree, depth first */
    private function order(int $id): array
    {
        $out = [];
        $walk = static function (array $elements) use (&$walk, &$out): void {
            foreach ($elements as $element) {
                $out[] = (string) $element['id'];
                $walk((array) ($element['elements'] ?? []));
            }
        };
        $walk(Elementor::elements($id));
        return $out;
    }

    public function test_get_outlines_the_page_with_text(): void
    {
        $id = $this->page();
        $page = $this->ok('elementor_get', ['id' => $id]);
        $this->assertTrue($page['built_with_elementor']);
        $this->assertSame('sec1', $page['elements'][0]['id']);
        $widgets = $page['elements'][0]['children'][0]['children'];
        $this->assertSame(['head1', 'text1'], array_column($widgets, 'id'));
        $this->assertSame('heading', $widgets[0]['widgetType']);
        $this->assertSame('Welcome', $widgets[0]['text']);
        $this->assertSame('Hello there', $widgets[1]['text']);

        $one = $this->ok('elementor_get', ['id' => $id, 'element' => 'head1']);
        $this->assertSame('h2', $one['element']['settings']['header_size']);

        $this->assertSame('not_found', $this->error_code('elementor_get', ['id' => $id, 'element' => 'nope']));
    }

    public function test_edit_runs_every_operation_in_one_save(): void
    {
        $id = $this->page();
        $result = $this->ok('elementor_edit', ['id' => $id, 'operations' => [
            ['op' => 'update', 'id' => 'head1', 'settings' => ['title' => 'Hi there', 'header_size' => null]],
            ['op' => 'insert', 'id' => 'head1', 'position' => 'after', 'element' => ['widget' => 'button', 'settings' => ['text' => 'Buy now']]],
            ['op' => 'duplicate', 'id' => 'text1'],
            ['op' => 'move', 'id' => 'text1', 'to' => 'head1', 'position' => 'before'],
        ]]);
        $this->assertCount(2, $result['inserted']);
        [$button, $copy] = $result['inserted'];
        $this->assertSame(['sec1', 'col1', 'text1', 'head1', $button, $copy], $this->order($id));

        $head = Elementor::at(Elementor::elements($id), (array) Elementor::locate(Elementor::elements($id), 'head1'));
        $this->assertSame('Hi there', $head['settings']['title']);
        $this->assertArrayNotHasKey('header_size', $head['settings']);
        // Elementor's plain-text fallback follows.
        $this->assertStringContainsString('Hi there', get_post($id)->post_content);

        $this->ok('elementor_edit', ['id' => $id, 'operations' => [['op' => 'remove', 'id' => $copy]]]);
        $this->assertNotContains($copy, $this->order($id));
    }

    public function test_bad_operations_name_the_operation(): void
    {
        $id = $this->page();
        $outcome = $this->call('elementor_edit', ['id' => $id, 'operations' => [
            ['op' => 'update', 'id' => 'head1', 'settings' => ['title' => 'Fine']],
            ['op' => 'update', 'id' => 'missing', 'settings' => ['title' => 'x']],
        ]]);
        $this->assertFalse($outcome->ok());
        $this->assertStringContainsString('Operation 2 (update)', $outcome->error()->get_error_message());
        // Nothing was saved.
        $this->assertSame('Welcome', Elementor::at(Elementor::elements($id), [0, 0, 0])['settings']['title']);

        $this->assertSame('unknown_widget', $this->error_code('elementor_edit', ['id' => $id, 'operations' => [['op' => 'insert', 'id' => 'head1', 'element' => ['widget' => 'no-such-widget']]]]));
        $this->assertSame('invalid_position', $this->error_code('elementor_edit', ['id' => $id, 'operations' => [['op' => 'insert', 'id' => 'sec1', 'position' => 'inside_end', 'element' => ['widget' => 'heading']]]]));
        $this->assertSame('invalid_position', $this->error_code('elementor_edit', ['id' => $id, 'operations' => [['op' => 'move', 'id' => 'sec1', 'to' => 'head1']]]));
    }

    public function test_a_widget_on_the_page_gets_a_wrapper(): void
    {
        $id = $this->page();
        $result = $this->ok('elementor_edit', ['id' => $id, 'operations' => [['op' => 'insert', 'position' => 'inside_end', 'element' => ['widget' => 'heading', 'settings' => ['title' => 'Footer note']]]]]);
        $elements = Elementor::elements($id);
        $last = end($elements);
        $this->assertContains($last['elType'], ['container', 'section']);
        $this->assertContains($result['inserted'][0], $this->order($id));
    }

    public function test_change_revert_restores_the_layout(): void
    {
        $id = $this->page();
        $outcome = $this->call('elementor_edit', ['id' => $id, 'operations' => [['op' => 'remove', 'id' => 'text1']]]);
        $this->assertTrue($outcome->ok());
        $this->assertNotContains('text1', $this->order($id));
        $this->ok('change_revert', ['change_id' => $outcome->changes[0]]);
        $this->assertSame(['sec1', 'col1', 'head1', 'text1'], $this->order($id));
    }

    public function test_plain_pages_convert_only_when_asked(): void
    {
        $id = self::factory()->post->create(['post_type' => 'page', 'post_content' => '<p>Old body</p>']);
        $this->assertSame('not_elementor', $this->error_code('elementor_edit', ['id' => $id, 'operations' => [['op' => 'insert', 'position' => 'inside_start', 'element' => ['widget' => 'heading', 'settings' => ['title' => 'New top']]]]]));
        $outcome = $this->call('elementor_edit', ['id' => $id, 'convert' => true, 'operations' => [['op' => 'insert', 'position' => 'inside_start', 'element' => ['widget' => 'heading', 'settings' => ['title' => 'New top']]]]]);
        $this->assertTrue($outcome->ok());
        $this->assertTrue(Elementor::is_built($id));
        $page = $this->ok('elementor_get', ['id' => $id, 'depth' => 5]);
        $json = (string) wp_json_encode($page['elements']);
        $this->assertStringContainsString('New top', $json);
        $this->assertStringContainsString('Old body', $json);

        // Undo gives the page back as it was, body included.
        $this->ok('change_revert', ['change_id' => $outcome->changes[0]]);
        $this->assertFalse(Elementor::is_built($id));
        $this->assertSame('<p>Old body</p>', get_post($id)->post_content);
        $this->assertSame([], Elementor::elements($id));
    }

    public function test_protected_and_draft_only(): void
    {
        $id = $this->page();
        Settings::update(['protected_posts' => [$id]]);
        $this->assertSame('concierge_protected', $this->error_code('elementor_edit', ['id' => $id, 'operations' => [['op' => 'remove', 'id' => 'text1']]]));

        Settings::update(['protected_posts' => [], 'draft_only' => true]);
        $result = $this->ok('elementor_edit', ['id' => $id, 'operations' => [['op' => 'update', 'id' => 'head1', 'settings' => ['title' => 'Proposed title']]]]);
        $proposal = (int) $result['saved_to'];
        $this->assertNotSame($id, $proposal);
        $this->assertNotEmpty($result['notices']);
        $this->assertSame('Welcome', Elementor::at(Elementor::elements($id), [0, 0, 0])['settings']['title']);
        $this->assertSame('Proposed title', Elementor::at(Elementor::elements($proposal), [0, 0, 0])['settings']['title']);

        // A second edit builds on the proposal.
        $again = $this->ok('elementor_edit', ['id' => $id, 'operations' => [['op' => 'remove', 'id' => 'text1']]]);
        $this->assertSame($proposal, (int) $again['saved_to']);
        $this->assertSame('Proposed title', Elementor::at(Elementor::elements($proposal), [0, 0, 0])['settings']['title']);

        // Applying it carries the layout over.
        Elementor::apply_proposal($proposal, $id);
        $this->assertSame('Proposed title', Elementor::at(Elementor::elements($id), [0, 0, 0])['settings']['title']);
        $this->assertNotContains('text1', $this->order($id));
    }

    public function test_widget_schema(): void
    {
        $list = $this->ok('elementor_widget_schema');
        $this->assertContains('heading', array_column($list['widgets'], 'name'));
        $this->assertContains('section', array_column($list['layout_elements'], 'name'));

        $heading = $this->ok('elementor_widget_schema', ['widget' => 'heading']);
        $controls = array_column($heading['controls'], null, 'name');
        $this->assertSame('text', $controls['title']['type'] === 'textarea' ? 'text' : $controls['title']['type']);
        $this->assertArrayHasKey('header_size', $controls);
        $this->assertArrayHasKey('options', $controls['header_size'], (string) wp_json_encode($controls['header_size']));

        $style = $this->ok('elementor_widget_schema', ['widget' => 'heading', 'tab' => 'style']);
        $this->assertContains('title_color', array_column($style['controls'], 'name'));
        $this->assertSame('unknown_widget', $this->error_code('elementor_widget_schema', ['widget' => 'nope']));
    }

    public function test_templates_list_and_apply(): void
    {
        $template = self::factory()->post->create(['post_type' => 'elementor_library', 'post_title' => 'Promo band', 'post_status' => 'publish']);
        update_post_meta($template, Elementor::TYPE, 'section');
        update_post_meta($template, Elementor::MODE, 'builder');
        update_post_meta($template, Elementor::DATA, wp_slash((string) wp_json_encode([[
            'id' => 'tsec', 'elType' => 'section', 'settings' => [], 'isInner' => false, 'elements' => [[
                'id' => 'tcol', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'isInner' => false, 'elements' => [
                    ['id' => 'thead', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Promo'], 'elements' => []],
                ],
            ]],
        ]])));

        $list = $this->ok('elementor_templates_list');
        $this->assertContains($template, array_column($list['items'], 'id'));

        $id = $this->page();
        $result = $this->ok('elementor_template_apply', ['id' => $id, 'template' => $template, 'element' => 'sec1', 'position' => 'before']);
        $ids = $this->order($id);
        $this->assertSame($result['inserted'][0], $ids[0]);
        $this->assertNotContains('tsec', $ids);
        $this->assertCount(7, $ids);
        $this->assertStringContainsString('Promo', (string) wp_json_encode(Elementor::elements($id)));
    }

    public function test_kit_colors_and_fonts(): void
    {
        $kit = $this->ok('elementor_kit_get');
        $this->assertContains('primary', array_column($kit['colors']['system'], 'id'));

        $outcome = $this->call('elementor_kit_update', [
            'colors' => [['id' => 'primary', 'color' => '#112233'], ['title' => 'Brand', 'color' => '#abcdef']],
            'typography' => [['id' => 'primary', 'font_family' => 'Inter', 'font_size' => '18px', 'line_height' => 1.4]],
        ]);
        $this->assertTrue($outcome->ok(), (string) $outcome->error()?->get_error_message());
        $updated = $outcome->result;
        $primary = array_column($updated['colors']['system'], null, 'id')['primary'];
        $this->assertSame('#112233', $primary['color']);
        $this->assertSame('Brand', $updated['colors']['custom'][array_key_last($updated['colors']['custom'])]['title']);
        $font = array_column($updated['typography']['system'], null, 'id')['primary'];
        $this->assertSame('Inter', $font['font_family']);
        $this->assertSame('18px', $font['font_size']);
        $this->assertSame('1.4em', $font['line_height']);

        $this->assertSame('invalid_color', $this->error_code('elementor_kit_update', ['colors' => [['id' => 'primary', 'color' => 'javascript:alert(1)']]]));
        $this->assertSame('invalid_change', $this->error_code('elementor_kit_update', ['colors' => [['id' => 'primary', 'remove' => true]]]));
        // Editors cannot change the kit.
        $this->assertSame('concierge_forbidden', $this->error_code('elementor_kit_update', ['colors' => [['id' => 'primary', 'color' => '#000000']]], self::$editor));

        $this->ok('change_revert', ['change_id' => $outcome->changes[0]]);
        $after = $this->ok('elementor_kit_get');
        $this->assertNotSame('#112233', array_column($after['colors']['system'], null, 'id')['primary']['color']);
        $this->assertNotContains('Brand', array_column($after['colors']['custom'], 'title'));
    }

    public function test_atomic_props_are_wrapped_and_validated(): void
    {
        $string = '\\Elementor\\Modules\\AtomicWidgets\\PropTypes\\Primitives\\String_Prop_Type';
        if (!class_exists($string)) {
            $this->markTestSkipped('This Elementor has no atomic elements.');
        }
        $type = new class () {
            /** @return array<string,object> */
            public static function get_props_schema(): array
            {
                return ['title' => \Elementor\Modules\AtomicWidgets\PropTypes\Primitives\String_Prop_Type::make(), 'tag' => \Elementor\Modules\AtomicWidgets\PropTypes\Primitives\String_Prop_Type::make()->enum(['h1', 'h2'])];
            }
        };
        $settings = Elementor::prepare_settings($type, ['title' => 'Hello', 'tag' => 'h2'], 'e-heading');
        $this->assertSame(['$$type' => 'string', 'value' => 'Hello'], $settings['title']);
        $this->assertWPError(Elementor::prepare_settings($type, ['tag' => 'h9'], 'e-heading'));
        $this->assertStringContainsString('Hello', Elementor::text(['elType' => 'widget', 'widgetType' => 'e-heading', 'settings' => $settings]));
    }
}

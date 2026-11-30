<?php

/**
 * Elementor: pages as trees of elements (containers, sections, columns, widgets), edited by
 * element id and saved through Elementor's own Document API, so revisions, the plain-text
 * fallback and CSS regeneration happen as in the editor.
 *
 * Both element families are handled: classic widgets (settings are plain values) and the
 * atomic elements of Elementor 4 (e-heading, e-flexbox…, settings are typed props
 * {"$$type": "string", "value": "…"}; plain values are wrapped for them here).
 *
 * boot() runs before Elementor loads: Elementor's classes are touched only inside callbacks.
 */

declare(strict_types=1);

namespace Concierge\Integrations;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Handlers;
use Concierge\Content\Posts;
use Concierge\Content\Proposals;
use Concierge\Content\Duplicator;
use Concierge\Policy\Guard;
use WP_Error;
use WP_Post;

final class Elementor
{
    public const DATA = '_elementor_data';
    public const SETTINGS = '_elementor_page_settings';
    public const MODE = '_elementor_edit_mode';
    public const TYPE = '_elementor_template_type';

    /** Settings that hold one value per sub-key: merged key by key, not replaced. */
    private const NESTED = ['__globals__', '__dynamic__'];

    /** Control types that carry text a visitor reads. */
    private const TEXT_CONTROLS = ['text', 'textarea', 'wysiwyg'];

    /** Control types that only arrange the panel. */
    private const PANEL_CONTROLS = ['section', 'tab', 'tabs', 'heading', 'divider', 'raw_html', 'deprecated_notice', 'alert', 'notice', 'button', 'hidden', 'popover_toggle_end'];

    /** @var array<string,array<string,list<string>|null>> text setting keys per widget type */
    private static array $text_keys = [];

    public static function boot(): void
    {
        Handlers::extend('elementor', [self::class, 'snapshot'], [self::class, 'restore']);
        // Proposals (drafts-only mode) carry Elementor data that the generic apply does not copy.
        add_action('concierge_proposal_applied', [self::class, 'apply_proposal'], 10, 2);
    }

    public static function active(): bool
    {
        return defined('ELEMENTOR_VERSION') && class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance);
    }

    // ------------------------------------------------------------------ undo

    /**
     * What undo keeps of a page or kit: its elements, its page settings, whether it is built
     *
     * with Elementor, and the post body (Elementor's text fallback, or the content a converted
     * page had before).
     *
     * @return array{data:array<int,mixed>|null,settings:array<string,mixed>|null,mode:string,content:string}|null
     */
    public static function snapshot(string $id): ?array
    {
        $post_id = (int) $id;
        $post = get_post($post_id);
        if (!$post) {
            return null;
        }
        $raw = get_metadata_raw('post', $post_id, self::DATA, true);
        $settings = get_post_meta($post_id, self::SETTINGS, true);
        return [
            'data' => $raw === null || $raw === '' ? null : self::decode($raw),
            'settings' => is_array($settings) && $settings !== [] ? $settings : null,
            'mode' => (string) get_post_meta($post_id, self::MODE, true),
            'content' => (string) $post->post_content,
        ];
    }

    public static function restore(string $id, mixed $before): bool|WP_Error
    {
        $post_id = (int) $id;
        $post = get_post($post_id);
        if (!$post || !is_array($before)) {
            return new WP_Error('not_found', 'The page no longer exists.', ['status' => 404]);
        }
        $is_kit = get_post_meta($post_id, self::TYPE, true) === 'kit';
        if (!current_user_can('edit_post', $post_id) || ($is_kit && !current_user_can('edit_theme_options'))) {
            return new WP_Error('forbidden', 'Your account cannot edit this page.', ['status' => 403]);
        }
        if ($before['data'] === null) {
            delete_metadata('post', $post_id, self::DATA);
        } else {
            update_metadata('post', $post_id, self::DATA, wp_slash((string) wp_json_encode($before['data'])));
        }
        if ($before['settings'] === null) {
            delete_metadata('post', $post_id, self::SETTINGS);
        } else {
            update_metadata('post', $post_id, self::SETTINGS, wp_slash($before['settings']));
        }
        if ($before['mode'] === '') {
            delete_metadata('post', $post_id, self::MODE);
        } else {
            update_metadata('post', $post_id, self::MODE, $before['mode']);
        }
        delete_metadata('post', $post_id, '_elementor_element_cache');
        if (isset($before['content']) && is_string($before['content']) && $before['content'] !== $post->post_content) {
            wp_update_post(wp_slash(['ID' => $post_id, 'post_content' => $before['content']]));
        }
        self::after_raw_write($post_id, $is_kit, !isset($before['content']));
        return true;
    }

    /** After meta was written directly: the plain-text fallback and the CSS follow. */
    private static function after_raw_write(int $post_id, bool $is_kit, bool $plain_text = true): void
    {
        clean_post_cache($post_id);
        if (!self::active()) {
            return;
        }
        try {
            if ($is_kit) {
                \Elementor\Plugin::$instance->files_manager->clear_cache();
                return;
            }
            if ($plain_text && get_post_meta($post_id, self::MODE, true) === 'builder') {
                \Elementor\Plugin::$instance->db->save_plain_text($post_id);
            }
            \Elementor\Core\Files\CSS\Post::create($post_id)->delete();
        } catch (\Throwable $e) {
            // The data is restored; a stale CSS file regenerates on the next edit.
            unset($e);
        }
    }

    /**
     * A proposal was applied to its original: carry the Elementor layout over too.
     */
    public static function apply_proposal(int $proposal_id, int $original_id): void
    {
        if (get_post_meta($proposal_id, self::MODE, true) !== 'builder' && get_post_meta($original_id, self::MODE, true) !== 'builder') {
            return;
        }
        $before = self::snapshot((string) $original_id);
        foreach ([self::DATA, self::SETTINGS, self::MODE, self::TYPE, '_elementor_version'] as $key) {
            $value = get_metadata_raw('post', $proposal_id, $key, true);
            if ($value === null) {
                delete_metadata('post', $original_id, $key);
            } else {
                update_metadata('post', $original_id, $key, wp_slash(maybe_unserialize($value)));
            }
        }
        delete_metadata('post', $original_id, '_elementor_element_cache');
        self::after_raw_write($original_id, false);
        ChangeSet::record('elementor', $original_id, $before, self::snapshot((string) $original_id), 'Applied the Elementor layout of proposal ' . $proposal_id);
    }

    // ------------------------------------------------------------------ documents

    /**
     * The post behind an Elementor document, checked: it exists, it is content these tools
     * handle (or an Elementor template), and the user may $cap it.
     */
    public static function find(int $id, string $cap = 'read_post'): WP_Post|WP_Error
    {
        $post = get_post($id);
        if ($post instanceof WP_Post && $post->post_type === 'elementor_library') {
            if (get_post_meta($id, self::TYPE, true) === 'kit') {
                return new WP_Error('invalid_post_type', 'That is the site kit: use elementor_kit_get and elementor_kit_update.', ['status' => 400]);
            }
            if (!current_user_can($cap, $id)) {
                return new WP_Error('forbidden', sprintf('Your account cannot %s template %d.', str_replace('_post', '', $cap), $id), ['status' => 403]);
            }
            return $post;
        }
        return Posts::find($id, $cap);
    }

    /** @return object|WP_Error the Elementor document */
    public static function document(int $id, bool $from_cache = true): object
    {
        if (!self::active()) {
            return new WP_Error('elementor_inactive', 'Elementor is not active on this site.', ['status' => 400]);
        }
        $document = \Elementor\Plugin::$instance->documents->get($id, $from_cache);
        if (!$document) {
            return new WP_Error('not_elementor', sprintf('Elementor cannot open item %d (its type is not supported by Elementor).', $id), ['status' => 400]);
        }
        return $document;
    }

    public static function is_built(int $post_id): bool
    {
        return get_post_meta($post_id, self::MODE, true) === 'builder';
    }

    /**
     * The saved element tree of a post.
     *
     * @return list<array<string,mixed>>
     */
    public static function elements(int $post_id): array
    {
        return self::decode(get_post_meta($post_id, self::DATA, true));
    }

    /** @return list<array<string,mixed>> */
    private static function decode(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    /**
     * The post whose elements an edit starts from: in drafts-only mode, a published page's
     * pending proposal when there is one (edits pile up there), else the page itself.
     */
    public static function editing(WP_Post $post): WP_Post
    {
        if (Guard::draft_only() && $post->post_status === 'publish') {
            $proposal = get_post(Proposals::pending_for($post->ID));
            if ($proposal instanceof WP_Post) {
                return $proposal;
            }
        }
        return $post;
    }

    /**
     * Saves a new element tree through the Document API, honouring the site's rules: protected
     * content is refused, and in drafts-only mode a published page gets a proposal instead.
     *
     * @param list<array<string,mixed>> $elements
     * @return array{saved_to:int,notices:list<string>}|WP_Error
     */
    public static function save(WP_Post $post, array $elements, string $summary, bool $convert = false): array|WP_Error
    {
        $writable = Guard::writable($post);
        if (is_wp_error($writable)) {
            return $writable;
        }
        $notices = [];
        $target = $post;
        if (Guard::draft_only() && $post->post_status === 'publish') {
            $proposal_id = Proposals::pending_for($post->ID);
            if ($proposal_id === 0) {
                $proposal_id = Duplicator::duplicate($post, ['status' => 'draft', 'title' => $post->post_title]);
                if (is_wp_error($proposal_id)) {
                    return $proposal_id;
                }
                update_post_meta($proposal_id, Proposals::META, $post->ID);
            }
            $target = get_post($proposal_id);
            if (!$target instanceof WP_Post) {
                return new WP_Error('proposal_failed', 'The proposal could not be created.');
            }
            $notices[] = sprintf(
                'This site only lets AI propose changes to published content. Your edit is saved in draft %d, linked to "%s" (%d); a person reviews and applies it.',
                $target->ID,
                $post->post_title,
                $post->ID
            );
        }
        $document = self::document($target->ID, false);
        if (is_wp_error($document)) {
            return $document;
        }
        $before = self::snapshot((string) $target->ID);
        try {
            if ($convert && !$document->is_built_with_elementor()) {
                $document->set_is_built_with_elementor(true);
            }
            $saved = $document->save(['elements' => $elements]);
        } catch (\Throwable $e) {
            if ($before !== null) {
                self::restore((string) $target->ID, $before);
            }
            return new WP_Error('elementor_save_failed', 'Elementor refused the change: ' . $e->getMessage(), ['status' => 400]);
        }
        if (!$saved) {
            return new WP_Error('forbidden', 'Elementor does not let your account edit this item (its post type may not be enabled for Elementor, or your role is excluded in Elementor\'s settings).', ['status' => 403]);
        }
        ChangeSet::record('elementor', $target->ID, $before, self::snapshot((string) $target->ID), $summary);
        return ['saved_to' => $target->ID, 'notices' => $notices];
    }

    // ------------------------------------------------------------------ reading

    /**
     * A compact outline: id, type, the text a visitor reads, children.
     *
     * @param list<array<string,mixed>> $elements
     * @return list<array<string,mixed>>
     */
    public static function outline(array $elements, int $depth = 8, bool $with_settings = false): array
    {
        $out = [];
        foreach ($elements as $element) {
            $node = [
                'id' => (string) ($element['id'] ?? ''),
                'elType' => (string) ($element['elType'] ?? ''),
            ];
            if (!empty($element['widgetType'])) {
                $node['widgetType'] = (string) $element['widgetType'];
            }
            if (!empty($element['isInner'])) {
                $node['inner'] = true;
            }
            $text = self::text($element);
            if ($text !== '') {
                $node['text'] = $text;
            }
            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
            if ($with_settings) {
                $node['settings'] = $settings === [] ? new \stdClass() : $settings;
            } elseif ($settings !== []) {
                $node['settings_count'] = count($settings);
            }
            $children = is_array($element['elements'] ?? null) ? $element['elements'] : [];
            if ($children !== []) {
                $node['children'] = $depth > 1 ? self::outline(array_values($children), $depth - 1, $with_settings) : sprintf('%d elements (raise depth to see them)', count($children));
            }
            $out[] = $node;
        }
        return $out;
    }

    /** The visitor-facing text of one element, shortened. */
    public static function text(array $element): string
    {
        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
        if ($settings === []) {
            return '';
        }
        $parts = [];
        $type = (string) ($element['widgetType'] ?? $element['elType'] ?? '');
        if (self::is_atomic($type)) {
            // Text props; enum strings (a tag, a layout choice) and ids are not text.
            $schema = self::props_schema(self::widget_type($type) ?? self::element_type($type)) ?? [];
            foreach ($settings as $key => $value) {
                if (str_starts_with((string) $key, '_') || !is_array($value) || !in_array($value['$$type'] ?? '', ['string', 'html', 'escaped-html', 'html-v2', 'html-v3'], true)) {
                    continue;
                }
                $prop = $schema[$key] ?? null;
                if ($prop !== null && method_exists($prop, 'get_enum') && $prop->get_enum()) {
                    continue;
                }
                $parts[] = self::strings($value['value'] ?? '');
            }
        } elseif (($element['elType'] ?? '') === 'widget') {
            foreach (self::text_keys($type) as $key => $fields) {
                if (!isset($settings[$key])) {
                    continue;
                }
                if ($fields === null) {
                    $parts[] = self::strings($settings[$key]);
                } elseif (is_array($settings[$key])) {
                    foreach ($settings[$key] as $row) {
                        foreach ($fields as $field) {
                            $parts[] = is_array($row) ? self::strings($row[$field] ?? '') : '';
                        }
                    }
                }
            }
        }
        $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(wp_strip_all_tags(implode(' · ', array_filter($parts))), ENT_QUOTES, 'UTF-8')));
        return mb_strlen($text) > 160 ? mb_substr($text, 0, 157) . '…' : $text;
    }

    /** Every string inside a value (typed props, html-v2 objects), joined. */
    private static function strings(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (!in_array($key, ['$$type', 'url', 'id', 'href', 'tag'], true)) {
                $out[] = self::strings($item);
            }
        }
        return implode(' ', array_filter($out));
    }

    /**
     * The settings of a classic widget that hold text, from its content controls: a text
     * control maps to null, a repeater to the text fields of its rows.
     *
     * @return array<string,list<string>|null>
     */
    private static function text_keys(string $widget): array
    {
        if (isset(self::$text_keys[$widget])) {
            return self::$text_keys[$widget];
        }
        $keys = [];
        $type = self::widget_type($widget);
        foreach ($type !== null ? (array) $type->get_controls() : [] as $name => $control) {
            if (!is_array($control) || ($control['tab'] ?? 'content') !== 'content' || !empty($control['parent'])) {
                continue;
            }
            $control_type = (string) ($control['type'] ?? '');
            if (in_array($control_type, self::TEXT_CONTROLS, true)) {
                $keys[(string) $name] = null;
            } elseif ($control_type === 'repeater' && is_array($control['fields'] ?? null)) {
                $fields = [];
                foreach ($control['fields'] as $field_name => $field) {
                    if (is_array($field) && in_array((string) ($field['type'] ?? ''), self::TEXT_CONTROLS, true)) {
                        $fields[] = (string) ($field['name'] ?? $field_name);
                    }
                }
                if ($fields !== []) {
                    $keys[(string) $name] = $fields;
                }
            }
        }
        return self::$text_keys[$widget] = $keys;
    }

    // ------------------------------------------------------------------ types

    public static function widget_type(string $name): ?object
    {
        if (!self::active() || $name === '') {
            return null;
        }
        $type = \Elementor\Plugin::$instance->widgets_manager->get_widget_types($name);
        return is_object($type) ? $type : null;
    }

    public static function element_type(string $el_type): ?object
    {
        if (!self::active() || $el_type === '' || $el_type === 'widget') {
            return null;
        }
        $type = \Elementor\Plugin::$instance->elements_manager->get_element_types($el_type);
        return is_object($type) ? $type : null;
    }

    public static function container_enabled(): bool
    {
        return self::element_type('container') !== null;
    }

    /** Whether a type name is one of Elementor 4's atomic elements (e-heading, e-flexbox…). */
    public static function is_atomic(string $type): bool
    {
        return str_starts_with($type, 'e-');
    }

    /**
     * The atomic props schema of an element or widget type, or null for classic ones.
     *
     * @return array<string,object>|null
     */
    public static function props_schema(?object $type): ?array
    {
        if ($type === null || !method_exists($type, 'get_props_schema')) {
            return null;
        }
        $schema = $type::get_props_schema();
        return is_array($schema) ? $schema : null;
    }

    /**
     * Classic widget controls, simplified for an AI: what each setting is called, its type,
     * default and choices.
     *
     * @return list<array<string,mixed>>
     */
    public static function controls(object $type, string $tab = 'content'): array
    {
        $out = [];
        foreach (self::full_controls($type) as $name => $control) {
            if (!is_array($control) || in_array((string) ($control['type'] ?? ''), self::PANEL_CONTROLS, true)) {
                continue;
            }
            if ($tab !== 'all' && ($control['tab'] ?? 'content') !== $tab) {
                continue;
            }
            if (!empty($control['parent'])) {
                // Responsive copies (name_tablet, name_mobile…) of a control listed already.
                continue;
            }
            $out[] = self::control((string) $name, $control);
        }
        return $out;
    }

    /**
     * Every control of a type with its labels and options. Outside the editor and REST
     * (WP-CLI, STDIO) Elementor builds lean controls without labels, options or tabs; for a
     * schema the full ones are built once, then dropped so the page render keeps the lean ones.
     *
     * @return array<string,mixed>
     */
    private static function full_controls(object $type): array
    {
        $performance = 'Elementor\Core\Frontend\Performance';
        if (!class_exists($performance)) {
            return (array) $type->get_controls();
        }
        if (!$performance::should_optimize_controls() || !self::active()) {
            return (array) $type->get_controls();
        }
        try {
            $flag = new \ReflectionProperty(\Elementor\Core\Frontend\Performance::class, 'is_frontend');
            $flag->setAccessible(true);
        } catch (\ReflectionException $e) {
            return (array) $type->get_controls();
        }
        $manager = \Elementor\Plugin::$instance->controls_manager;
        $flag->setValue(null, false);
        try {
            $manager->delete_stack($type);
            $controls = (array) $type->get_controls();
            $manager->delete_stack($type);
        } finally {
            $flag->setValue(null, true);
        }
        return $controls;
    }

    /**
     * @param array<string,mixed> $control
     * @return array<string,mixed>
     */
    private static function control(string $name, array $control): array
    {
        $item = ['name' => $name, 'type' => (string) ($control['type'] ?? '')];
        if (!empty($control['label']) && is_string($control['label'])) {
            $item['label'] = wp_strip_all_tags($control['label']);
        }
        if (isset($control['default']) && $control['default'] !== '' && $control['default'] !== []) {
            $item['default'] = $control['default'];
        }
        if (!empty($control['options']) && is_array($control['options'])) {
            $options = [];
            foreach ($control['options'] as $value => $label) {
                $options[(string) $value] = is_array($label) ? wp_strip_all_tags((string) ($label['title'] ?? $value)) : wp_strip_all_tags((string) $label);
            }
            $item['options'] = $options;
        }
        if (!empty($control['condition']) && is_array($control['condition'])) {
            $item['condition'] = $control['condition'];
        }
        if (!empty($control['responsive']) || !empty($control['is_responsive'])) {
            $item['responsive'] = true;
        }
        if (!empty($control['global'])) {
            $item['global'] = true;
        }
        if (!empty($control['size_units']) && is_array($control['size_units'])) {
            $item['size_units'] = array_values($control['size_units']);
        }
        if (($control['type'] ?? '') === 'repeater' && !empty($control['fields']) && is_array($control['fields'])) {
            $fields = [];
            foreach ($control['fields'] as $field_name => $field) {
                if (is_array($field) && !in_array((string) ($field['type'] ?? ''), self::PANEL_CONTROLS, true)) {
                    $fields[] = self::control((string) ($field['name'] ?? $field_name), $field);
                }
            }
            $item['fields'] = $fields;
        }
        return $item;
    }

    /**
     * Atomic props, as the JSON schema Elementor publishes for each.
     *
     * @param array<string,object> $schema
     * @return array<string,mixed>
     */
    public static function props(array $schema): array
    {
        $out = [];
        foreach ($schema as $key => $prop) {
            if (method_exists($prop, 'to_json_schema')) {
                $out[$key] = $prop->to_json_schema();
            } elseif ($prop instanceof \JsonSerializable) {
                $out[$key] = $prop->jsonSerialize();
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ writing

    /**
     * A new element, complete and checked: shorthand expanded, ids generated, types known,
     * atomic values wrapped and validated.
     *
     * @param array<string,mixed> $spec
     * @param array<string,bool> $ids ids in use (updated)
     * @return array<string,mixed>|WP_Error
     */
    public static function build(array $spec, array &$ids): array|WP_Error
    {
        if (isset($spec['widget']) && !isset($spec['elType'])) {
            $spec = ['elType' => 'widget', 'widgetType' => (string) $spec['widget'], 'settings' => $spec['settings'] ?? []];
        }
        $el_type = (string) ($spec['elType'] ?? '');
        if ($el_type === '') {
            return new WP_Error('invalid_element', 'An element needs elType ("container", "section", "column", "widget", or an atomic type like "e-flexbox"), or the shorthand {"widget": "heading", "settings": {…}}.');
        }
        $settings = $spec['settings'] ?? [];
        if (!is_array($settings)) {
            return new WP_Error('invalid_element', 'settings must be an object.');
        }
        $element = [
            'id' => self::new_id($ids),
            'elType' => $el_type,
            'settings' => $settings,
            'elements' => [],
        ];
        if ($el_type === 'widget') {
            $widget = (string) ($spec['widgetType'] ?? '');
            $type = self::widget_type($widget);
            if ($type === null) {
                return new WP_Error('unknown_widget', sprintf('There is no widget "%s" on this site. elementor_widget_schema without a widget lists them.', $widget));
            }
            $element['widgetType'] = $widget;
        } else {
            $type = self::element_type($el_type);
            if ($type === null) {
                $hint = $el_type === 'container' ? ' Flexbox containers are switched off on this site: use a section with columns.' : '';
                return new WP_Error('unknown_element', sprintf('There is no element type "%s" on this site.%s', $el_type, $hint));
            }
            $element['isInner'] = !empty($spec['isInner']);
        }
        $prepared = self::prepare_settings($type, $settings, $element['widgetType'] ?? $el_type);
        if (is_wp_error($prepared)) {
            return $prepared;
        }
        $element['settings'] = $prepared;
        foreach (is_array($spec['elements'] ?? null) ? $spec['elements'] : [] as $child_spec) {
            if (!is_array($child_spec)) {
                return new WP_Error('invalid_element', 'elements must be a list of elements.');
            }
            $child = self::build($child_spec, $ids);
            if (is_wp_error($child)) {
                return $child;
            }
            $fits = self::fits($element, $child);
            if (is_wp_error($fits)) {
                return $fits;
            }
            $element['elements'][] = self::nest($element, $child);
        }
        return $element;
    }

    /**
     * Atomic settings: plain values become typed props, and the result must pass Elementor's
     * own validation. Classic settings pass through.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>|WP_Error
     */
    public static function prepare_settings(object $type, array $settings, string $name): array|WP_Error
    {
        $schema = self::props_schema($type);
        if ($schema === null) {
            return $settings;
        }
        foreach ($settings as $key => $value) {
            $prop = $schema[$key] ?? null;
            if ($prop === null || $value === null || (is_array($value) && isset($value['$$type']))) {
                continue;
            }
            if (is_scalar($value) && is_a($prop, '\Elementor\Modules\AtomicWidgets\PropTypes\Base\Plain_Prop_Type')) {
                $settings[$key] = ['$$type' => $prop::get_key(), 'value' => $value];
            }
        }
        if (class_exists('\Elementor\Modules\AtomicWidgets\Parsers\Props_Parser')) {
            $result = \Elementor\Modules\AtomicWidgets\Parsers\Props_Parser::make($schema)->validate($settings);
            if (!$result->is_valid()) {
                return new WP_Error('invalid_settings', sprintf(
                    'Settings of "%s" are not valid: %s. Atomic props look like {"$$type": "string", "value": "…"}; elementor_widget_schema shows each one.',
                    $name,
                    $result->errors()->to_string()
                ));
            }
        }
        return $settings;
    }

    /**
     * Whether $child may go inside $parent (null: the page itself).
     *
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     */
    public static function fits(?array $parent, array $child): bool|WP_Error
    {
        $child_type = (string) $child['elType'];
        $parent_type = $parent === null ? 'page' : (string) $parent['elType'];
        $label = $child_type === 'widget' ? 'a widget' : 'a ' . $child_type;
        if ($parent_type === 'widget') {
            return new WP_Error('invalid_position', sprintf('Widgets hold no elements: put %s before or after the widget, or inside its container.', $label));
        }
        if ($parent_type === 'section' && $child_type !== 'column') {
            return new WP_Error('invalid_position', sprintf('A section holds only columns: put %s inside one of its columns.', $label));
        }
        if ($child_type === 'column' && $parent_type !== 'section') {
            return new WP_Error('invalid_position', 'A column goes only inside a section.');
        }
        if ($child_type === 'section' && !in_array($parent_type, ['page', 'column'], true)) {
            return new WP_Error('invalid_position', 'A section goes on the page or inside a column (as an inner section).');
        }
        if ($child_type === 'widget' && $parent_type === 'page') {
            return new WP_Error('invalid_position', 'Widgets need a container (or a section column) around them.');
        }
        return true;
    }

    /**
     * The child as it sits in the parent (inner sections and containers are flagged).
     *
     * @param array<string,mixed>|null $parent
     * @param array<string,mixed> $child
     * @return array<string,mixed>
     */
    public static function nest(?array $parent, array $child): array
    {
        if ($child['elType'] !== 'widget') {
            $child['isInner'] = $parent !== null;
        }
        return $child;
    }

    /**
     * A widget placed straight on the page gets the wrapper the editor would give it: a
     * container, or a section with one column where containers are off.
     *
     * @param array<string,mixed> $widget
     * @param array<string,bool> $ids
     * @return array<string,mixed>
     */
    public static function wrap(array $widget, array &$ids): array
    {
        if (self::is_atomic((string) ($widget['widgetType'] ?? '')) && self::element_type('e-flexbox') !== null) {
            return ['id' => self::new_id($ids), 'elType' => 'e-flexbox', 'settings' => [], 'elements' => [$widget], 'isInner' => false];
        }
        if (self::container_enabled()) {
            return ['id' => self::new_id($ids), 'elType' => 'container', 'settings' => [], 'elements' => [$widget], 'isInner' => false];
        }
        $column = ['id' => self::new_id($ids), 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => [$widget], 'isInner' => false];
        return ['id' => self::new_id($ids), 'elType' => 'section', 'settings' => [], 'elements' => [$column], 'isInner' => false];
    }

    /**
     * A copy with fresh ids everywhere (duplicates, templates).
     *
     * @param array<string,mixed> $element
     * @param array<string,bool> $ids
     * @return array<string,mixed>
     */
    public static function reid(array $element, array &$ids): array
    {
        $element['id'] = self::new_id($ids);
        if (!empty($element['elements']) && is_array($element['elements'])) {
            foreach ($element['elements'] as $i => $child) {
                if (is_array($child)) {
                    $element['elements'][$i] = self::reid($child, $ids);
                }
            }
        }
        return $element;
    }

    /** @param array<string,bool> $ids */
    public static function new_id(array &$ids): string
    {
        do {
            $id = self::active() ? (string) \Elementor\Utils::generate_random_string() : dechex(wp_rand(0x1000000, 0xfffffff));
            $id = substr(str_pad($id, 7, '0', STR_PAD_LEFT), 0, 8);
        } while (isset($ids[$id]));
        $ids[$id] = true;
        return $id;
    }

    /**
     * Every id in a tree.
     *
     * @param list<array<string,mixed>> $elements
     * @return array<string,bool>
     */
    public static function ids(array $elements): array
    {
        $out = [];
        foreach ($elements as $element) {
            $out[(string) ($element['id'] ?? '')] = true;
            if (!empty($element['elements']) && is_array($element['elements'])) {
                $out += self::ids(array_values($element['elements']));
            }
        }
        return $out;
    }

    /**
     * Where an element is: the list of indexes from the page down to it.
     *
     * @param list<array<string,mixed>> $elements
     * @return list<int>|null
     */
    public static function locate(array $elements, string $id): ?array
    {
        foreach ($elements as $i => $element) {
            if ((string) ($element['id'] ?? '') === $id) {
                return [(int) $i];
            }
            if (!empty($element['elements']) && is_array($element['elements'])) {
                $inner = self::locate(array_values($element['elements']), $id);
                if ($inner !== null) {
                    return array_merge([(int) $i], $inner);
                }
            }
        }
        return null;
    }

    /**
     * @param list<array<string,mixed>> $elements
     * @param list<int> $path
     * @return array<string,mixed>|null
     */
    public static function at(array $elements, array $path): ?array
    {
        $node = null;
        $list = $elements;
        foreach ($path as $index) {
            if (!isset($list[$index])) {
                return null;
            }
            $node = $list[$index];
            $list = is_array($node['elements'] ?? null) ? array_values($node['elements']) : [];
        }
        return $node;
    }

    /**
     * Applies a change to the list of children at $parent_path ([] = the page).
     *
     * @param list<array<string,mixed>> $elements
     * @param list<int> $parent_path
     * @param callable(list<array<string,mixed>>):list<array<string,mixed>> $change
     * @return list<array<string,mixed>>
     */
    public static function with_children(array $elements, array $parent_path, callable $change): array
    {
        if ($parent_path === []) {
            return array_values($change($elements));
        }
        $index = array_shift($parent_path);
        $node = $elements[$index];
        $node['elements'] = self::with_children(array_values(is_array($node['elements'] ?? null) ? $node['elements'] : []), $parent_path, $change);
        $elements[$index] = $node;
        return $elements;
    }

    /**
     * Merges settings: keys replaced, null removes one, __globals__/__dynamic__ merged per key.
     *
     * @param array<string,mixed> $current
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    public static function merge_settings(array $current, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($current[$key]);
            } elseif (in_array($key, self::NESTED, true) && is_array($value)) {
                $nested = is_array($current[$key] ?? null) ? $current[$key] : [];
                foreach ($value as $sub => $sub_value) {
                    if ($sub_value === null) {
                        unset($nested[$sub]);
                    } else {
                        $nested[$sub] = $sub_value;
                    }
                }
                if ($nested === []) {
                    unset($current[$key]);
                } else {
                    $current[$key] = $nested;
                }
            } else {
                $current[$key] = $value;
            }
        }
        return $current;
    }

    /**
     * Runs the operations of elementor_edit on a tree.
     *
     * @param list<array<string,mixed>> $elements
     * @param list<array<string,mixed>> $operations
     * @return array{elements:list<array<string,mixed>>,inserted:list<string>}|WP_Error
     */
    public static function apply(array $elements, array $operations): array|WP_Error
    {
        $ids = self::ids($elements);
        $inserted = [];
        foreach (array_values($operations) as $n => $op) {
            $result = self::operation($elements, $op, $ids);
            if (is_wp_error($result)) {
                return new WP_Error($result->get_error_code(), sprintf('Operation %d (%s): %s', $n + 1, (string) ($op['op'] ?? '?'), $result->get_error_message()), ['status' => 400]);
            }
            [$elements, $new] = $result;
            if ($new !== null) {
                $inserted[] = $new;
            }
        }
        return ['elements' => $elements, 'inserted' => $inserted];
    }

    /**
     * @param list<array<string,mixed>> $elements
     * @param array<string,mixed> $op
     * @param array<string,bool> $ids
     * @return array{0:list<array<string,mixed>>,1:string|null}|WP_Error
     */
    private static function operation(array $elements, array $op, array &$ids): array|WP_Error
    {
        $kind = (string) ($op['op'] ?? '');
        $id = isset($op['id']) ? (string) $op['id'] : '';
        $path = $id === '' ? null : self::locate($elements, $id);
        if ($id !== '' && $path === null) {
            return new WP_Error('not_found', sprintf('No element with id "%s" (elementor_get lists them).', $id));
        }
        switch ($kind) {
            case 'update':
                if ($path === null) {
                    return new WP_Error('missing_id', 'update needs the id of the element to change.');
                }
                if (!isset($op['settings']) || !is_array($op['settings'])) {
                    return new WP_Error('missing_settings', 'update needs settings (an object; null removes a setting).');
                }
                $node = (array) self::at($elements, $path);
                $type = ($node['elType'] ?? '') === 'widget' ? self::widget_type((string) ($node['widgetType'] ?? '')) : self::element_type((string) ($node['elType'] ?? ''));
                $settings = self::merge_settings(is_array($node['settings'] ?? null) ? $node['settings'] : [], $op['settings']);
                if ($type !== null) {
                    $settings = self::prepare_settings($type, $settings, (string) ($node['widgetType'] ?? $node['elType']));
                    if (is_wp_error($settings)) {
                        return $settings;
                    }
                }
                $parent_path = array_slice($path, 0, -1);
                $index = (int) end($path);
                $elements = self::with_children($elements, $parent_path, static function (array $list) use ($index, $settings): array {
                    $list[$index]['settings'] = $settings;
                    return $list;
                });
                return [$elements, null];

            case 'insert':
                $spec = $op['element'] ?? null;
                if (!is_array($spec)) {
                    return new WP_Error('missing_element', 'insert needs element: {"widget": "heading", "settings": {"title": "…"}} or a full element {"elType": "container", "elements": […]}.');
                }
                $new = self::build($spec, $ids);
                if (is_wp_error($new)) {
                    return $new;
                }
                $placed = self::place($elements, $new, $path, (string) ($op['position'] ?? ($path === null ? 'inside_end' : 'after')), $ids);
                return is_wp_error($placed) ? $placed : [$placed, $new['id']];

            case 'remove':
                if ($path === null) {
                    return new WP_Error('missing_id', 'remove needs the id of the element to remove.');
                }
                $index = (int) end($path);
                $elements = self::with_children($elements, array_slice($path, 0, -1), static function (array $list) use ($index): array {
                    unset($list[$index]);
                    return array_values($list);
                });
                return [$elements, null];

            case 'duplicate':
                if ($path === null) {
                    return new WP_Error('missing_id', 'duplicate needs the id of the element to copy.');
                }
                $copy = self::reid((array) self::at($elements, $path), $ids);
                $index = (int) end($path);
                $elements = self::with_children($elements, array_slice($path, 0, -1), static function (array $list) use ($index, $copy): array {
                    array_splice($list, $index + 1, 0, [$copy]);
                    return $list;
                });
                return [$elements, (string) $copy['id']];

            case 'move':
                if ($path === null) {
                    return new WP_Error('missing_id', 'move needs the id of the element to move.');
                }
                $to = isset($op['to']) ? (string) $op['to'] : '';
                if ($to === $id) {
                    return new WP_Error('invalid_position', 'An element cannot move next to or into itself.');
                }
                $node = (array) self::at($elements, $path);
                if ($to !== '' && isset(self::ids([$node])[$to])) {
                    return new WP_Error('invalid_position', 'An element cannot move inside itself.');
                }
                $index = (int) end($path);
                $without = self::with_children($elements, array_slice($path, 0, -1), static function (array $list) use ($index): array {
                    unset($list[$index]);
                    return array_values($list);
                });
                $target = $to === '' ? null : self::locate($without, $to);
                if ($to !== '' && $target === null) {
                    return new WP_Error('not_found', sprintf('No element with id "%s" to move to.', $to));
                }
                $placed = self::place($without, $node, $target, (string) ($op['position'] ?? ($target === null ? 'inside_end' : 'after')), $ids);
                return is_wp_error($placed) ? $placed : [$placed, null];
        }
        return new WP_Error('invalid_op', 'op must be update, insert, remove, move or duplicate.');
    }

    /**
     * Puts an element before/after a reference element, or at the start/end inside it
     * (no reference: the page).
     *
     * @param list<array<string,mixed>> $elements
     * @param array<string,mixed> $element
     * @param list<int>|null $ref
     * @param array<string,bool> $ids
     * @return list<array<string,mixed>>|WP_Error
     */
    public static function place(array $elements, array $element, ?array $ref, string $position, array &$ids): array|WP_Error
    {
        if (!in_array($position, ['before', 'after', 'inside_start', 'inside_end'], true)) {
            return new WP_Error('invalid_position', 'position must be before, after, inside_start or inside_end.');
        }
        if ($ref === null && in_array($position, ['before', 'after'], true)) {
            return new WP_Error('invalid_position', 'before and after need the id of a reference element; without an id use inside_start or inside_end (top or bottom of the page).');
        }
        if ($ref === null || str_starts_with($position, 'inside')) {
            $parent_path = $ref ?? [];
            $parent = $ref === null ? null : self::at($elements, $ref);
            $index = $position === 'inside_start' ? 0 : PHP_INT_MAX;
        } else {
            $parent_path = array_slice($ref, 0, -1);
            $parent = $parent_path === [] ? null : self::at($elements, $parent_path);
            $index = (int) end($ref) + ($position === 'after' ? 1 : 0);
        }
        if ($parent === null && $element['elType'] === 'widget') {
            $element = self::wrap($element, $ids);
        }
        $fits = self::fits($parent, $element);
        if (is_wp_error($fits)) {
            return $fits;
        }
        $element = self::nest($parent, $element);
        return self::with_children($elements, $parent_path, static function (array $list) use ($index, $element): array {
            array_splice($list, min($index, count($list)), 0, [$element]);
            return $list;
        });
    }

    // ------------------------------------------------------------------ kit

    /** @return object|WP_Error the active kit document */
    public static function kit(): object
    {
        if (!self::active()) {
            return new WP_Error('elementor_inactive', 'Elementor is not active on this site.', ['status' => 400]);
        }
        $id = (int) \Elementor\Plugin::$instance->kits_manager->get_active_id();
        $kit = $id ? \Elementor\Plugin::$instance->documents->get($id, false) : null;
        if (!$kit || !$kit->get_main_id()) {
            return new WP_Error('no_kit', 'This site has no active Elementor kit (open Elementor once to create it).', ['status' => 404]);
        }
        return $kit;
    }

    /** @return array<string,mixed> */
    public static function kit_summary(object $kit): array
    {
        $colors = static fn ($rows): array => array_values(array_map(static fn ($row): array => [
            'id' => (string) ($row['_id'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'color' => (string) ($row['color'] ?? ''),
        ], is_array($rows) ? array_filter($rows, 'is_array') : []));
        $fonts = static fn ($rows): array => array_values(array_map([self::class, 'typography_out'], is_array($rows) ? array_filter($rows, 'is_array') : []));
        return [
            'kit_id' => (int) $kit->get_main_id(),
            'colors' => ['system' => $colors($kit->get_settings('system_colors')), 'custom' => $colors($kit->get_settings('custom_colors'))],
            'typography' => ['system' => $fonts($kit->get_settings('system_typography')), 'custom' => $fonts($kit->get_settings('custom_typography'))],
            'usage' => 'In a classic widget, point a setting at a global with "__globals__": {"title_color": "globals/colors?id=primary", "typography_typography": "globals/typography?id=accent"}.',
        ];
    }

    /** Typography fields of a kit row, with sizes written as "16px". */
    public static function typography_out(array $row): array
    {
        $out = ['id' => (string) ($row['_id'] ?? ''), 'title' => (string) ($row['title'] ?? '')];
        foreach (['font_family', 'font_weight', 'font_style', 'text_transform', 'text_decoration'] as $field) {
            if (isset($row['typography_' . $field]) && $row['typography_' . $field] !== '') {
                $out[$field] = (string) $row['typography_' . $field];
            }
        }
        foreach (['font_size', 'line_height', 'letter_spacing', 'word_spacing'] as $field) {
            $value = $row['typography_' . $field] ?? null;
            if (is_array($value) && isset($value['size']) && $value['size'] !== '') {
                $out[$field] = $value['size'] . ($value['unit'] ?? '');
            }
        }
        return $out;
    }

    /**
     * Kit typography from the AI's fields (font_size "18px", line_height 1.5…).
     *
     * @param array<string,mixed> $in
     * @param array<string,mixed> $row the existing row
     * @return array<string,mixed>
     */
    public static function typography_in(array $in, array $row): array
    {
        $row['typography_typography'] = 'custom';
        foreach (['font_family', 'font_weight', 'font_style', 'text_transform', 'text_decoration'] as $field) {
            if (array_key_exists($field, $in)) {
                $row['typography_' . $field] = sanitize_text_field((string) $in[$field]);
            }
        }
        $units = ['font_size' => 'px', 'line_height' => 'em', 'letter_spacing' => 'px', 'word_spacing' => 'px'];
        foreach ($units as $field => $default_unit) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            $value = $in[$field];
            if ($value === null || $value === '') {
                unset($row['typography_' . $field]);
                continue;
            }
            if (is_array($value)) {
                $size = $value['size'] ?? '';
                $unit = (string) ($value['unit'] ?? $default_unit);
            } elseif (preg_match('/^\s*(-?[0-9.]+)\s*([a-z%]*)\s*$/i', (string) $value, $m)) {
                $size = $m[1];
                $unit = $m[2] !== '' ? strtolower($m[2]) : $default_unit;
            } else {
                continue;
            }
            $row['typography_' . $field] = ['unit' => $unit, 'size' => is_numeric($size) ? $size + 0 : $size, 'sizes' => []];
        }
        return $row;
    }

    /**
     * Saves kit settings through the kit document (which clears the site's CSS).
     *
     * @param array<string,mixed> $settings the complete settings
     */
    public static function save_kit(object $kit, array $settings, string $summary): bool|WP_Error
    {
        $id = (int) $kit->get_main_id();
        $before = self::snapshot((string) $id);
        try {
            $saved = $kit->save(['settings' => $settings]);
        } catch (\Throwable $e) {
            return new WP_Error('elementor_save_failed', 'Elementor refused the change: ' . $e->getMessage(), ['status' => 400]);
        }
        if (!$saved) {
            return new WP_Error('forbidden', 'Elementor does not let your account edit the site kit.', ['status' => 403]);
        }
        ChangeSet::record('elementor', $id, $before, self::snapshot((string) $id), $summary);
        return true;
    }
}

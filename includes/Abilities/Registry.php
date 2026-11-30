<?php

/**
 * The catalog: Concierge's modules, their tools, and the abilities other plugins publish.
 *
 * Module files (modules/*.php) return arrays of tool definitions and are read only when
 * WordPress builds its abilities registry, which it does lazily, the first time something
 * asks for an ability. A module whose plugin is not active is never read.
 */

declare(strict_types=1);

namespace Concierge\Abilities;

use Concierge\Settings;

final class Registry
{
    /** @var array<string,Tool> keyed by ability name */
    private static array $tools = [];
    private static bool $loaded = false;

    public static function boot(): void
    {
        add_action('wp_abilities_api_categories_init', [self::class, 'register_categories']);
        add_action('wp_abilities_api_init', [self::class, 'register_abilities']);
    }

    /**
     * Every module: its label, what it does, its file, and when it can load.
     *
     * @return array<string,array{label:string,description:string,file:string,group:string,available:bool}>
     */
    public static function modules(): array
    {
        $modules = [
            'site' => [__('Site', 'concierge'), __('Site overview, health, search, activity and undo.', 'concierge'), 'site.php', 'core', true],
            'content' => [__('Content', 'concierge'), __('Posts, pages and custom post types: read, write, revisions, bulk edits.', 'concierge'), 'content.php', 'core', true],
            'blocks' => [__('Blocks', 'concierge'), __('Block-level editing, block types and patterns.', 'concierge'), 'blocks.php', 'core', true],
            'media' => [__('Media', 'concierge'), __('Media library: upload, describe, edit images.', 'concierge'), 'media.php', 'core', true],
            'taxonomies' => [__('Categories and tags', 'concierge'), __('Taxonomies and their terms.', 'concierge'), 'taxonomies.php', 'core', true],
            'comments' => [__('Comments', 'concierge'), __('Read, reply to and moderate comments.', 'concierge'), 'comments.php', 'core', true],
            'users' => [__('Users', 'concierge'), __('List, create and edit users and roles.', 'concierge'), 'users.php', 'core', true],
            'appearance' => [__('Appearance', 'concierge'), __('Menus, navigation, templates, global styles, widgets, custom CSS.', 'concierge'), 'appearance.php', 'core', true],
            'settings' => [__('Settings', 'concierge'), __('Site settings, permalinks, reading.', 'concierge'), 'settings.php', 'core', true],
            'extensions' => [__('Plugins and themes', 'concierge'), __('Install, activate safely, update and remove plugins and themes.', 'concierge'), 'extensions.php', 'core', true],
            'maintenance' => [__('Maintenance', 'concierge'), __('Caches, cron, rewrite rules, maintenance mode.', 'concierge'), 'maintenance.php', 'core', true],
            'woocommerce' => ['WooCommerce', __('Products, stock, orders, customers, coupons, reports.', 'concierge'), 'integrations/woocommerce.php', 'integration', class_exists('WooCommerce')],
            'seo' => [__('SEO', 'concierge'), __('Titles, descriptions, audits and redirects with Yoast SEO or Rank Math.', 'concierge'), 'integrations/seo.php', 'integration', defined('WPSEO_VERSION') || class_exists('RankMath') || defined('REDIRECTION_VERSION')],
            'elementor' => ['Elementor', __('Edit Elementor pages element by element, templates, global kit.', 'concierge'), 'integrations/elementor.php', 'integration', defined('ELEMENTOR_VERSION')],
            'acf' => ['ACF', __('Advanced Custom Fields: field groups and values.', 'concierge'), 'integrations/acf.php', 'integration', function_exists('acf_get_field_groups')],
            'languages' => [__('Languages', 'concierge'), __('Translations with Polylang or WPML.', 'concierge'), 'integrations/languages.php', 'integration', function_exists('pll_languages_list') || defined('ICL_SITEPRESS_VERSION')],
            'developer' => [__('Developer', 'concierge'), __('Files, database, debug log, WP-CLI, PHP. Administrators only.', 'concierge'), 'developer.php', 'developer', true],
        ];
        $out = [];
        foreach ($modules as $id => [$label, $description, $file, $group, $available]) {
            $out[$id] = compact('label', 'description', 'file', 'group', 'available');
        }
        return $out;
    }

    public static function register_categories(): void
    {
        foreach (self::modules() as $id => $module) {
            wp_register_ability_category('concierge-' . $id, [
                'label' => 'Concierge: ' . $module['label'],
                'description' => $module['description'],
            ]);
        }
    }

    public static function register_abilities(): void
    {
        self::load();
        $expose = (bool) Settings::get('expose_abilities');
        foreach (self::$tools as $tool) {
            wp_register_ability($tool->ability, [
                'label' => $tool->label,
                'description' => $tool->description,
                'category' => 'concierge-' . $tool->module,
                'input_schema' => $tool->input,
                'output_schema' => $tool->output ?? [],
                'execute_callback' => static fn ($input = null) => Executor::from_ability($tool, is_array($input) ? $input : []),
                'permission_callback' => static fn ($input = null) => $tool->can(is_array($input) ? $input : []),
                'meta' => [
                    'annotations' => [
                        'readonly' => $tool->readonly,
                        'destructive' => $tool->destructive,
                        'idempotent' => $tool->idempotent,
                    ],
                    'show_in_rest' => $expose,
                    'mcp' => ['public' => $expose, 'type' => 'tool'],
                    'concierge' => ['module' => $tool->module, 'scope' => $tool->scope],
                ],
            ]);
        }
    }

    /** Reads the module files once. */
    private static function load(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        foreach (self::modules() as $id => $module) {
            if (!$module['available']) {
                continue;
            }
            $file = CONCIERGE_DIR . 'modules/' . $module['file'];
            if (!is_readable($file)) {
                continue;
            }
            try {
                $defs = require $file;
            } catch (\Throwable $e) {
                // One broken module (a bad edit, a missing class) must not take the others down.
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log(sprintf('Concierge: module %s failed to load: %s', $id, $e->getMessage())); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
                continue;
            }
            if (!is_array($defs)) {
                continue;
            }
            $order = 0;
            foreach ($defs as $name => $def) {
                $tool = Tool::define($id, $name, $def, $order++);
                self::$tools[$tool->ability] = $tool;
            }
        }

        /**
         * Lets other code add tools to Concierge's own catalog, or change one.
         *
         * @param array<string,Tool> $tools Keyed by ability name.
         */
        self::$tools = apply_filters('concierge_tools', self::$tools);
    }

    /**
     * Every tool that exists, enabled or not: Concierge's own, then other plugins' public abilities.
     *
     * @return array<string,Tool>
     */
    public static function all(): array
    {
        // Asking WordPress for its abilities builds the registry, which loads our modules.
        $abilities = function_exists('wp_get_abilities') ? wp_get_abilities() : [];
        self::load();

        $tools = self::$tools;
        foreach ($abilities as $ability) {
            $name = $ability->get_name();
            if (isset($tools[$name]) || str_starts_with($name, 'concierge/')) {
                continue;
            }
            $meta = $ability->get_meta();
            $public = !empty($meta['mcp']['public']) || !empty($meta['public']);
            if (!$public) {
                continue;
            }
            $tools[$name] = self::wrap($ability);
        }
        uasort($tools, static function (Tool $a, Tool $b): int {
            $modules = array_keys(self::modules());
            $ma = $a->third_party ? PHP_INT_MAX : (int) array_search($a->module, $modules, true);
            $mb = $b->third_party ? PHP_INT_MAX : (int) array_search($b->module, $modules, true);
            return [$ma, $a->order, $a->ability] <=> [$mb, $b->order, $b->ability];
        });
        return $tools;
    }

    /**
     * Tools the current settings switch on (module on, tool not disabled, third-party allowed).
     *
     * @return array<string,Tool>
     */
    public static function enabled(): array
    {
        $disabled = (array) Settings::get('disabled_tools');
        $third = (array) Settings::get('third_party');
        $out = [];
        foreach (self::all() as $name => $tool) {
            if ($tool->third_party) {
                if (!Settings::module_enabled('abilities') || !in_array($name, $third, true)) {
                    continue;
                }
            } elseif (!Settings::module_enabled($tool->module) || in_array($tool->short_name(), $disabled, true)) {
                continue;
            }
            /** Whether one tool is offered. */
            if (apply_filters('concierge_tool_enabled', true, $tool)) {
                $out[$name] = $tool;
            }
        }
        return $out;
    }

    public static function find_by_mcp_name(string $name): ?Tool
    {
        foreach (self::all() as $tool) {
            if ($tool->mcp_name() === $name) {
                return $tool;
            }
        }
        return null;
    }

    private static function wrap(\WP_Ability $ability): Tool
    {
        $meta = $ability->get_meta();
        $ann = is_array($meta['annotations'] ?? null) ? $meta['annotations'] : [];
        $readonly = (bool) ($ann['readonly'] ?? false);
        $input = $ability->get_input_schema();
        if ($input === [] || ($input['type'] ?? '') !== 'object') {
            // Abilities without input, or with a scalar input, are offered as an object with one `input` field.
            $input = $input === []
                ? ['type' => 'object', 'properties' => [], 'additionalProperties' => false]
                : ['type' => 'object', 'properties' => ['input' => $input], 'required' => ['input']];
        }
        return new Tool(
            ability: $ability->get_name(),
            module: 'abilities',
            label: $ability->get_label(),
            description: $ability->get_description(),
            scope: $readonly ? 'content:read' : 'abilities:run',
            input: $input,
            output: $ability->get_output_schema() ?: null,
            execute: null,
            capability: static fn (array $in): bool|\WP_Error => $ability->check_permissions($in === [] ? null : $in),
            readonly: $readonly,
            destructive: (bool) ($ann['destructive'] ?? !$readonly),
            idempotent: (bool) ($ann['idempotent'] ?? false),
            open_world: true,
            third_party: true,
        );
    }

    /** Only for tests: forget the loaded modules. */
    public static function reset(): void
    {
        self::$tools = [];
        self::$loaded = false;
    }
}

<?php

/**
 * Plugins and themes: list, install from WordPress.org, activate safely, update, remove.
 *
 * Concierge never deactivates or deletes itself. Where the site forbids file changes
 * (DISALLOW_FILE_MODS, or a filesystem that needs FTP credentials), the tools say so.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Audit\ChangeSet;
use Concierge\Safety\SafeActivation;

$load = static function (): void {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
    require_once ABSPATH . 'wp-admin/includes/theme.php';
    require_once ABSPATH . 'wp-admin/includes/update.php';
};

$can_write_files = static function () use ($load): bool|WP_Error {
    if (!wp_is_file_mod_allowed('concierge')) {
        return new WP_Error('file_mods_disabled', 'This site forbids installing and updating code (DISALLOW_FILE_MODS).', ['status' => 403]);
    }
    $load();
    if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
        return new WP_Error('filesystem', 'WordPress needs FTP credentials to change files on this server, so this must be done from the dashboard.', ['status' => 409]);
    }
    return true;
};

/** A plugin by its file (akismet/akismet.php) or folder slug (akismet). */
$plugin_file = static function (string $plugin) use ($load): string|WP_Error {
    $load();
    $all = get_plugins();
    if (isset($all[$plugin])) {
        return $plugin;
    }
    foreach (array_keys($all) as $file) {
        if (strtok($file, '/') === $plugin || $file === $plugin . '.php') {
            return $file;
        }
    }
    return new WP_Error('not_found', sprintf('No installed plugin "%s". See plugins_list.', $plugin), ['status' => 404]);
};

$self = static fn (string $file): bool => $file === plugin_basename(CONCIERGE_FILE);

$skin_errors = static function (WP_Ajax_Upgrader_Skin $skin, mixed $result): ?WP_Error {
    if (is_wp_error($result)) {
        return $result;
    }
    if ($skin->get_errors()->has_errors()) {
        return $skin->get_errors();
    }
    if ($result === false || $result === null) {
        return new WP_Error('failed', 'WordPress could not complete it. ' . implode(' ', array_map('wp_strip_all_tags', $skin->get_upgrade_messages())));
    }
    return null;
};

return [
    'plugins-list' => [
        'label' => 'List plugins',
        'description' => 'Installed plugins: name, file, version, active or not, available update.',
        'readonly' => true,
        'scope' => 'extensions:manage',
        'capability' => 'activate_plugins',
        'input' => ['status' => ['type' => 'string', 'enum' => ['all', 'active', 'inactive', 'update'], 'default' => 'all']],
        'execute' => static function (array $in) use ($load): array {
            $load();
            $updates = get_site_transient('update_plugins');
            $out = [];
            foreach (get_plugins() as $file => $data) {
                $active = is_plugin_active($file);
                $update = $updates->response[$file]->new_version ?? null;
                if (($in['status'] === 'active' && !$active) || ($in['status'] === 'inactive' && $active) || ($in['status'] === 'update' && !$update)) {
                    continue;
                }
                $out[] = array_filter([
                    'name' => $data['Name'],
                    'plugin' => $file,
                    'version' => $data['Version'],
                    'active' => $active,
                    'update' => $update,
                    'author' => wp_strip_all_tags($data['Author']),
                    'description' => mb_substr(wp_strip_all_tags($data['Description']), 0, 140),
                    'auto_updates' => in_array($file, (array) get_site_option('auto_update_plugins', []), true) ?: null,
                ], static fn ($v) => $v !== null && $v !== '');
            }
            return ['plugins' => $out];
        },
    ],

    'plugin-install' => [
        'label' => 'Install a plugin',
        'description' => 'Installs a plugin from the WordPress.org directory by its slug (the part of its wordpress.org/plugins/<slug>/ address). activate: true then activates it safely.',
        'scope' => 'extensions:manage',
        'capability' => 'install_plugins',
        'open_world' => true,
        'input' => ['slug' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$'], 'activate' => ['type' => 'boolean', 'default' => false]],
        'required' => ['slug'],
        'execute' => static function (array $in) use ($can_write_files, $skin_errors, $plugin_file): array|WP_Error {
            $ok = $can_write_files();
            if (is_wp_error($ok)) {
                return $ok;
            }
            $api = plugins_api('plugin_information', ['slug' => $in['slug'], 'fields' => ['sections' => false, 'short_description' => true]]);
            if (is_wp_error($api)) {
                return new WP_Error('not_found', sprintf('"%s" is not in the WordPress.org directory.', $in['slug']), ['status' => 404]);
            }
            $api = (object) $api;
            $skin = new WP_Ajax_Upgrader_Skin();
            $result = (new Plugin_Upgrader($skin))->install($api->download_link);
            $error = $skin_errors($skin, $result);
            if ($error) {
                return $error;
            }
            $file = $plugin_file((string) $in['slug']);
            if (is_wp_error($file)) {
                return $file;
            }
            ChangeSet::touch('plugin', $file);
            $out = ['installed' => $api->name, 'plugin' => $file, 'version' => $api->version];
            if ($in['activate']) {
                $activated = SafeActivation::activate_plugin($file);
                $out['activation'] = is_wp_error($activated) ? ['error' => $activated->get_error_message()] : $activated;
            }
            return $out;
        },
    ],

    'plugin-activate' => [
        'label' => 'Activate a plugin',
        'description' => 'Activates an installed plugin, then checks the site still loads; if it broke the site, the plugin is deactivated again and the error is returned.',
        'scope' => 'extensions:manage',
        'capability' => 'activate_plugins',
        'input' => ['plugin' => ['type' => 'string', 'description' => 'Plugin file or slug, from plugins_list.']],
        'required' => ['plugin'],
        'execute' => static function (array $in) use ($plugin_file): array|WP_Error {
            $file = $plugin_file((string) $in['plugin']);
            if (is_wp_error($file)) {
                return $file;
            }
            $result = SafeActivation::activate_plugin($file);
            if (!is_wp_error($result) && empty($result['already'])) {
                ChangeSet::record('plugin', $file, ['active' => false], ['active' => true], 'Activated ' . $file);
            }
            return $result;
        },
    ],

    'plugin-deactivate' => [
        'label' => 'Deactivate a plugin',
        'description' => 'Deactivates a plugin (its settings and data stay). Concierge cannot deactivate itself.',
        'scope' => 'extensions:manage',
        'capability' => 'activate_plugins',
        'input' => ['plugin' => ['type' => 'string']],
        'required' => ['plugin'],
        'execute' => static function (array $in) use ($plugin_file, $self): array|WP_Error {
            $file = $plugin_file((string) $in['plugin']);
            if (is_wp_error($file)) {
                return $file;
            }
            if ($self($file)) {
                return new WP_Error('forbidden', 'Concierge cannot deactivate itself. Do it from the Plugins screen.', ['status' => 403]);
            }
            if (!is_plugin_active($file)) {
                return ['plugin' => $file, 'active' => false, 'already' => true];
            }
            deactivate_plugins($file);
            ChangeSet::record('plugin', $file, ['active' => true], ['active' => false], 'Deactivated ' . $file);
            return ['plugin' => $file, 'active' => false];
        },
    ],

    'plugin-delete' => [
        'label' => 'Delete a plugin',
        'description' => 'Deletes an inactive plugin\'s files (and whatever data its uninstall routine removes). Cannot be undone.',
        'scope' => 'extensions:manage',
        'destructive' => true,
        'capability' => 'delete_plugins',
        'input' => ['plugin' => ['type' => 'string']],
        'required' => ['plugin'],
        'execute' => static function (array $in) use ($plugin_file, $self, $can_write_files): array|WP_Error {
            $ok = $can_write_files();
            if (is_wp_error($ok)) {
                return $ok;
            }
            $file = $plugin_file((string) $in['plugin']);
            if (is_wp_error($file)) {
                return $file;
            }
            if ($self($file) || is_plugin_active($file)) {
                return new WP_Error('forbidden', 'Only inactive plugins other than Concierge can be deleted.', ['status' => 403]);
            }
            $result = delete_plugins([$file]);
            if (is_wp_error($result) || !$result) {
                return is_wp_error($result) ? $result : new WP_Error('delete_failed', 'WordPress could not delete it.');
            }
            ChangeSet::touch('plugin', $file);
            return ['deleted' => $file];
        },
    ],

    'themes-list' => [
        'label' => 'List themes',
        'description' => 'Installed themes: name, stylesheet (its id), version, which is active, parent, available update, block theme or classic.',
        'readonly' => true,
        'scope' => 'extensions:manage',
        'capability' => 'switch_themes',
        'execute' => static function (array $in): array {
            $updates = get_site_transient('update_themes');
            $active = get_stylesheet();
            $out = [];
            foreach (wp_get_themes() as $stylesheet => $theme) {
                $out[] = array_filter([
                    'name' => $theme->get('Name'),
                    'stylesheet' => $stylesheet,
                    'version' => $theme->get('Version'),
                    'active' => $stylesheet === $active,
                    'parent' => $theme->parent() ? $theme->get_template() : null,
                    'block_theme' => $theme->is_block_theme(),
                    'update' => $updates->response[$stylesheet]['new_version'] ?? null,
                ], static fn ($v) => $v !== null);
            }
            return ['themes' => $out];
        },
    ],

    'theme-install' => [
        'label' => 'Install a theme',
        'description' => 'Installs a theme from the WordPress.org directory by its slug. It is not activated (use theme_activate).',
        'scope' => 'extensions:manage',
        'capability' => 'install_themes',
        'open_world' => true,
        'input' => ['slug' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$']],
        'required' => ['slug'],
        'execute' => static function (array $in) use ($can_write_files, $skin_errors): array|WP_Error {
            $ok = $can_write_files();
            if (is_wp_error($ok)) {
                return $ok;
            }
            $api = themes_api('theme_information', ['slug' => $in['slug'], 'fields' => ['sections' => false]]);
            if (is_wp_error($api)) {
                return new WP_Error('not_found', sprintf('"%s" is not in the WordPress.org theme directory.', $in['slug']), ['status' => 404]);
            }
            $api = (object) $api;
            $skin = new WP_Ajax_Upgrader_Skin();
            $result = (new Theme_Upgrader($skin))->install($api->download_link);
            $error = $skin_errors($skin, $result);
            if ($error) {
                return $error;
            }
            ChangeSet::touch('theme', (string) $in['slug']);
            return ['installed' => $api->name, 'stylesheet' => $in['slug'], 'version' => $api->version];
        },
    ],

    'theme-activate' => [
        'label' => 'Activate a theme',
        'description' => 'Switches the site to another installed theme, then checks the site still loads; if not, the previous theme comes back. This changes how the whole site looks: ask first.',
        'scope' => 'extensions:manage',
        'destructive' => true,
        'capability' => 'switch_themes',
        'input' => ['stylesheet' => ['type' => 'string']],
        'required' => ['stylesheet'],
        'execute' => static function (array $in): array|WP_Error {
            $result = SafeActivation::switch_theme((string) $in['stylesheet']);
            if (!is_wp_error($result)) {
                ChangeSet::record('theme', 'active', ['stylesheet' => $result['previous']], ['stylesheet' => $result['theme']], 'Switched theme to ' . $result['theme']);
            }
            return $result;
        },
    ],

    'theme-delete' => [
        'label' => 'Delete a theme',
        'description' => 'Deletes an inactive theme\'s files. Cannot be undone.',
        'scope' => 'extensions:manage',
        'destructive' => true,
        'capability' => 'delete_themes',
        'input' => ['stylesheet' => ['type' => 'string']],
        'required' => ['stylesheet'],
        'execute' => static function (array $in) use ($can_write_files): array|WP_Error {
            $ok = $can_write_files();
            if (is_wp_error($ok)) {
                return $ok;
            }
            $stylesheet = (string) $in['stylesheet'];
            if (in_array($stylesheet, [get_stylesheet(), get_template()], true)) {
                return new WP_Error('forbidden', 'The active theme (and its parent) cannot be deleted.', ['status' => 403]);
            }
            if (!wp_get_theme($stylesheet)->exists()) {
                return new WP_Error('not_found', 'No such theme.', ['status' => 404]);
            }
            $result = delete_theme($stylesheet);
            if (is_wp_error($result) || !$result) {
                return is_wp_error($result) ? $result : new WP_Error('delete_failed', 'WordPress could not delete it.');
            }
            ChangeSet::touch('theme', $stylesheet);
            return ['deleted' => $stylesheet];
        },
    ],

    'updates-check' => [
        'label' => 'Check for updates',
        'description' => 'Asks WordPress.org for updates now and lists what can be updated: WordPress itself, plugins, themes, translations.',
        'readonly' => true,
        'scope' => 'extensions:manage',
        'capability' => 'update_plugins',
        'open_world' => true,
        'execute' => static function (array $in) use ($load): array {
            $load();
            wp_version_check([], true);
            wp_update_plugins();
            wp_update_themes();
            $core = get_core_updates(['dismissed' => false]);
            $plugins = [];
            foreach ((array) (get_site_transient('update_plugins')->response ?? []) as $file => $update) {
                $plugins[] = ['plugin' => $file, 'new_version' => $update->new_version ?? ''];
            }
            $themes = [];
            foreach ((array) (get_site_transient('update_themes')->response ?? []) as $stylesheet => $update) {
                $themes[] = ['theme' => $stylesheet, 'new_version' => $update['new_version'] ?? ''];
            }
            $core_update = is_array($core) && isset($core[0]) && $core[0]->response === 'upgrade' ? $core[0]->current : null;
            return array_filter([
                'wordpress' => $core_update ? ['current' => get_bloginfo('version'), 'available' => $core_update, 'note' => 'WordPress itself is updated from the dashboard.'] : null,
                'plugins' => $plugins,
                'themes' => $themes,
                'translations' => count(wp_get_translation_updates()),
            ], static fn ($v) => $v !== null);
        },
    ],

    'updates-run' => [
        'label' => 'Run updates',
        'description' => 'Updates plugins, themes or translations (all available, or the ones listed), then checks the site still loads. WordPress itself is updated from the dashboard.',
        'scope' => 'extensions:manage',
        'capability' => 'update_plugins',
        'open_world' => true,
        'input' => [
            'type' => ['type' => 'string', 'enum' => ['plugins', 'themes', 'translations']],
            'items' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Plugin files or theme stylesheets; empty for all with an update.'],
        ],
        'required' => ['type'],
        'execute' => static function (array $in) use ($can_write_files): array|WP_Error {
            $ok = $can_write_files();
            if (is_wp_error($ok)) {
                return $ok;
            }
            $skin = new WP_Ajax_Upgrader_Skin();
            if ($in['type'] === 'translations') {
                $result = (new Language_Pack_Upgrader($skin))->bulk_upgrade();
                return ['translations' => is_array($result) ? count($result) : 0];
            }
            if ($in['type'] === 'plugins') {
                if (!current_user_can('update_plugins')) {
                    return new WP_Error('forbidden', 'Your account cannot update plugins.', ['status' => 403]);
                }
                $available = array_keys((array) (get_site_transient('update_plugins')->response ?? []));
                $items = !empty($in['items']) ? array_values(array_intersect((array) $in['items'], $available)) : $available;
                if ($items === []) {
                    return ['updated' => [], 'note' => 'Nothing to update.'];
                }
                $result = (new Plugin_Upgrader($skin))->bulk_upgrade($items);
            } else {
                if (!current_user_can('update_themes')) {
                    return new WP_Error('forbidden', 'Your account cannot update themes.', ['status' => 403]);
                }
                $available = array_keys((array) (get_site_transient('update_themes')->response ?? []));
                $items = !empty($in['items']) ? array_values(array_intersect((array) $in['items'], $available)) : $available;
                if ($items === []) {
                    return ['updated' => [], 'note' => 'Nothing to update.'];
                }
                $result = (new Theme_Upgrader($skin))->bulk_upgrade($items);
            }
            $updated = [];
            $failed = [];
            foreach ((array) $result as $item => $outcome) {
                if ($outcome === true || is_array($outcome)) {
                    $updated[] = $item;
                    ChangeSet::touch(rtrim((string) $in['type'], 's'), (string) $item);
                } else {
                    $failed[] = ['item' => $item, 'error' => is_wp_error($outcome) ? $outcome->get_error_message() : 'failed'];
                }
            }
            $health = SafeActivation::check();
            return array_filter([
                'updated' => $updated,
                'failed' => $failed,
                'site_ok' => $health['healthy'],
                'warning' => $health['healthy'] === false ? 'After the update the site shows an error: ' . ($health['problem'] ?? '') . ' Deactivate the plugin that changed, or restore it from a backup.' : ($health['problem'] ?? null),
            ], static fn ($v) => $v !== null && $v !== []);
        },
    ],
];

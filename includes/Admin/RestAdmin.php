<?php

/**
 * The admin app's API: settings, the tool catalog and runner, connections, activity with
 * undo, proposals, diagnostics. Cookie-authenticated (the REST nonce) and for people who can
 * manage options only.
 */

declare(strict_types=1);

namespace Concierge\Admin;

use Concierge\Abilities\Executor;
use Concierge\Abilities\Registry;
use Concierge\Audit\Logger;
use Concierge\Audit\Revert;
use Concierge\Connection;
use Concierge\Content\Proposals;
use Concierge\Install\Installer;
use Concierge\Mcp\Endpoint;
use Concierge\Mcp\Instructions;
use Concierge\OAuth\Grants;
use Concierge\Policy\Access;
use Concierge\Policy\Scopes;
use Concierge\Settings;
use WP_Error;
use WP_REST_Request;

final class RestAdmin
{
    private const NS = 'concierge/v1';

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
    }

    public static function can(): bool
    {
        return current_user_can('manage_options');
    }

    public static function routes(): void
    {
        $admin = ['permission_callback' => [self::class, 'can']];
        $route = static fn (string $path, array $args) => register_rest_route(self::NS, '/admin' . $path, $args + $admin);

        $route('/state', ['methods' => 'GET', 'callback' => [self::class, 'state']]);
        $route('/overview', ['methods' => 'GET', 'callback' => [self::class, 'overview']]);
        $route('/settings', ['methods' => 'POST', 'callback' => [self::class, 'save_settings']]);
        $route('/tools', ['methods' => 'GET', 'callback' => [self::class, 'tools']]);
        $route('/tools/run', ['methods' => 'POST', 'callback' => [self::class, 'run_tool']]);
        $route('/connections', ['methods' => 'GET', 'callback' => [self::class, 'connections']]);
        $route('/connections/(?P<id>\d+)', ['methods' => 'DELETE', 'callback' => [self::class, 'revoke']]);
        $route('/connections/revoke-all', ['methods' => 'POST', 'callback' => [self::class, 'revoke_all']]);
        $route('/activity', ['methods' => 'GET', 'callback' => [self::class, 'activity']]);
        $route('/activity/revert', ['methods' => 'POST', 'callback' => [self::class, 'revert']]);
        $route('/activity/export', ['methods' => 'GET', 'callback' => [self::class, 'export']]);
        $route('/proposals', ['methods' => 'GET', 'callback' => [self::class, 'proposals']]);
        $route('/proposals/(?P<id>\d+)/apply', ['methods' => 'POST', 'callback' => [self::class, 'apply_proposal']]);
        $route('/proposals/(?P<id>\d+)', ['methods' => 'DELETE', 'callback' => [self::class, 'discard_proposal']]);
        $route('/diagnostics', ['methods' => 'GET', 'callback' => static fn () => ['checks' => Diagnostics::run()]]);
    }

    /** @return array<string,mixed> everything the app needs to start */
    public static function state(): array
    {
        $roles = [];
        foreach (wp_roles()->roles as $slug => $role) {
            $roles[] = ['value' => $slug, 'label' => translate_user_role($role['name'])];
        }
        $types = [];
        foreach (get_post_types(['show_in_rest' => true], 'objects') as $name => $type) {
            if ($name === 'wp_block' || !in_array($name, \Concierge\Content\Posts::INTERNAL, true)) {
                $types[] = ['value' => $name, 'label' => $type->labels->name];
            }
        }
        $protected = [];
        foreach ((array) Settings::get('protected_posts') as $id) {
            $post = get_post((int) $id);
            if ($post) {
                $protected[] = ['id' => $post->ID, 'title' => $post->post_title, 'type' => $post->post_type];
            }
        }
        return [
            'settings' => Settings::all(),
            'endpoint' => Endpoint::url(),
            'site' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'version' => CONCIERGE_VERSION,
            'roles' => $roles,
            'post_types' => $types,
            'protected' => $protected,
            'scopes' => Scopes::all(),
            'presets' => Scopes::presets(),
            'ip_presets' => Access::known_ranges(),
            'instructions' => Instructions::build(),
            'profile_url' => admin_url('profile.php#concierge-connections'),
            'developer_constants' => [
                'CONCIERGE_DEVELOPER' => defined('CONCIERGE_DEVELOPER') && CONCIERGE_DEVELOPER,
                'CONCIERGE_ALLOW_PHP_EVAL' => defined('CONCIERGE_ALLOW_PHP_EVAL') && CONCIERGE_ALLOW_PHP_EVAL,
            ],
        ];
    }

    /**
     * The overview: AI access, connections, the last seven days of calls and changes, the
     * latest calls and the proposals waiting for review.
     *
     * @return array<string,mixed>
     */
    public static function overview(): array
    {
        global $wpdb;
        $log = Installer::table('log');
        $changes = Installer::table('changes');
        $since = gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS);
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table names
        $calls = (array) $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'error'), 0) AS failed, COALESCE(SUM(status = 'denied'), 0) AS refused FROM {$log} WHERE created_at >= %s",
            $since
        ), ARRAY_A);
        $changed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$changes} WHERE created_at >= %s", $since));
        // phpcs:enable

        $grants = Grants::for_user(0);
        $last_used = array_filter(array_map(static fn (array $g) => (string) ($g['last_used_at'] ?? ''), $grants));
        $latest = new WP_REST_Request('GET', '/');
        $latest->set_param('per_page', 6);

        return [
            'enabled' => (bool) Settings::get('enabled'),
            'tools' => count(Registry::enabled()),
            'connections' => [
                'total' => count($grants),
                'people' => count(array_unique(array_map(static fn (array $g) => (int) $g['user_id'], $grants))),
                'last_used' => $last_used ? max($last_used) : null,
            ],
            'week' => [
                'calls' => (int) ($calls['total'] ?? 0),
                'failed' => (int) ($calls['failed'] ?? 0),
                'refused' => (int) ($calls['refused'] ?? 0),
                'changes' => $changed,
            ],
            'recent' => self::activity($latest)['items'],
            'proposals' => Proposals::pending_count(),
            'endpoint' => Endpoint::url(),
        ];
    }

    /** @return array<string,mixed> */
    public static function save_settings(WP_REST_Request $request): array
    {
        $changes = (array) $request->get_json_params();
        $before = Settings::all();
        Settings::update(array_intersect_key($changes, Settings::defaults()));
        $after = Settings::all();
        // Expose or hide the abilities in WordPress's own REST API: rebuild on the next request.
        if ($before['expose_abilities'] !== $after['expose_abilities']) {
            Registry::reset();
        }
        return ['settings' => $after, 'instructions' => Instructions::build()];
    }

    /** @return array<string,mixed> */
    public static function tools(): array
    {
        $enabled = Registry::enabled();
        $tools = [];
        foreach (Registry::all() as $name => $tool) {
            $tools[] = [
                'name' => $tool->mcp_name(),
                'ability' => $tool->ability,
                'short' => $tool->short_name(),
                'module' => $tool->module,
                'label' => $tool->label,
                'description' => $tool->description,
                'scope' => $tool->scope,
                'readonly' => $tool->readonly,
                'destructive' => $tool->destructive,
                'third_party' => $tool->third_party,
                'enabled' => isset($enabled[$name]),
                'input' => $tool->input,
            ];
        }
        $modules = [];
        foreach (Registry::modules() as $id => $module) {
            $modules[] = ['id' => $id] + $module;
        }
        $modules[] = ['id' => 'abilities', 'label' => __('Other plugins\' abilities', 'concierge'), 'description' => __('Abilities other plugins publish for AI (WordPress Abilities API).', 'concierge'), 'file' => '', 'group' => 'abilities', 'available' => true];
        return ['tools' => $tools, 'modules' => $modules];
    }

    /** @return array<string,mixed>|WP_Error */
    public static function run_tool(WP_REST_Request $request): array|WP_Error
    {
        $tool = Registry::find_by_mcp_name((string) $request->get_param('tool'));
        if ($tool === null) {
            return new WP_Error('not_found', __('No such tool.', 'concierge'), ['status' => 404]);
        }
        $input = $request->get_param('input');
        $outcome = Executor::call($tool, is_array($input) ? $input : [], Connection::for_current_user('admin'));
        return [
            'ok' => $outcome->ok(),
            'result' => $outcome->ok() ? $outcome->result : null,
            'error' => $outcome->error()?->get_error_message(),
            'log_id' => $outcome->log_id,
            'changes' => $outcome->changes,
        ];
    }

    /** @return array<string,mixed> */
    public static function connections(): array
    {
        $out = [];
        foreach (Grants::for_user(0) as $grant) {
            $user = get_userdata((int) $grant['user_id']);
            $out[] = [
                'id' => $grant['id'],
                'user' => $user ? $user->display_name : '#' . $grant['user_id'],
                'user_id' => $grant['user_id'],
                'type' => $grant['type'],
                'client' => $grant['client_name'],
                'verified' => $grant['verified'],
                'scopes' => $grant['scopes'],
                'created' => $grant['created_at'],
                'last_used' => $grant['last_used_at'],
                'last_ip' => $grant['last_ip'],
                'expires' => $grant['expires_at'],
            ];
        }
        return ['connections' => $out];
    }

    /** @return array<string,mixed> */
    public static function revoke(WP_REST_Request $request): array
    {
        return ['revoked' => Grants::revoke((int) $request['id'])];
    }

    /** @return array<string,mixed> */
    public static function revoke_all(): array
    {
        return ['revoked' => Grants::revoke_all()];
    }

    /** @return array<string,mixed> */
    public static function activity(WP_REST_Request $request): array
    {
        $filters = [];
        foreach (['tool', 'status', 'object', 'since'] as $key) {
            $value = $request->get_param($key);
            if (is_string($value) && $value !== '') {
                $filters[$key] = sanitize_text_field($value);
            }
        }
        foreach (['user_id', 'grant_id', 'page', 'per_page'] as $key) {
            if ($request->get_param($key)) {
                $filters[$key] = absint($request->get_param($key));
            }
        }
        $result = Logger::query($filters);
        $names = [];
        foreach ($result['items'] as &$row) {
            $uid = (int) $row['user_id'];
            $names[$uid] ??= ($u = get_userdata($uid)) ? $u->display_name : ($uid ? '#' . $uid : '—');
            $row['user'] = $names[$uid];
        }
        unset($row);
        return $result;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function revert(WP_REST_Request $request): array|WP_Error
    {
        // Undo handlers for objects of the tool modules live in the modules: load them.
        Registry::all();
        $force = (bool) $request->get_param('force');
        if ($request->get_param('change_id')) {
            return Revert::change((int) $request->get_param('change_id'), $force);
        }
        if ($request->get_param('log_id')) {
            return Revert::log((int) $request->get_param('log_id'), $force);
        }
        return new WP_Error('missing', 'change_id or log_id', ['status' => 400]);
    }

    /** CSV of the activity log (the filters of the screen apply). */
    public static function export(WP_REST_Request $request): void
    {
        $request->set_param('per_page', 200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="concierge-activity-' . gmdate('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ($out === false) {
            exit;
        }
        // Cells starting with = + - @ would run as formulas in spreadsheets: quote them.
        $cell = static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
        fputcsv($out, ['id', 'time_utc', 'user', 'client', 'channel', 'tool', 'status', 'message', 'objects', 'duration_ms', 'ip']);
        for ($page = 1; $page <= 50; $page++) {
            $request->set_param('page', $page);
            $rows = self::activity($request)['items'];
            foreach ($rows as $row) {
                fputcsv($out, array_map($cell, [$row['id'], $row['created_at'], $row['user'], $row['client'], $row['channel'], $row['tool'], $row['status'], $row['message'], implode(' ', $row['objects']), $row['duration_ms'], $row['ip']]));
            }
            if (count($rows) < 200) {
                break;
            }
        }
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /** @return array<string,mixed> */
    public static function proposals(): array
    {
        $out = [];
        $posts = get_posts([
            'post_type' => 'any',
            'post_status' => ['draft', 'pending'],
            'meta_key' => Proposals::META, // phpcs:ignore WordPress.DB.SlowDBQuery
            'posts_per_page' => 100,
            'suppress_filters' => true,
        ]);
        foreach ($posts as $post) {
            $original = (int) get_post_meta($post->ID, Proposals::META, true);
            $out[] = [
                'id' => $post->ID,
                'title' => $post->post_title,
                'original' => $original,
                'original_title' => get_the_title($original),
                'modified' => $post->post_modified_gmt,
                'edit' => get_edit_post_link($post->ID, 'raw'),
                'diff' => wp_text_diff((string) get_post_field('post_content', $original), $post->post_content, ['title_left' => __('Published', 'concierge'), 'title_right' => __('Proposed', 'concierge')]) ?: '',
                'view' => get_permalink($original),
                'preview' => get_preview_post_link($post),
            ];
        }
        return ['proposals' => $out];
    }

    /** @return array<string,mixed>|WP_Error */
    public static function apply_proposal(WP_REST_Request $request): array|WP_Error
    {
        \Concierge\Audit\ChangeSet::begin();
        $result = Proposals::apply((int) $request['id']);
        if (is_wp_error($result)) {
            return $result;
        }
        // Recorded as a change by a person, so it can be undone from the activity log too.
        \Concierge\Audit\ChangeSet::commit(0);
        return $result;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function discard_proposal(WP_REST_Request $request): array|WP_Error
    {
        $id = (int) $request['id'];
        if (!get_post_meta($id, Proposals::META, true) || !current_user_can('delete_post', $id)) {
            return new WP_Error('not_found', 'No such proposal.', ['status' => 404]);
        }
        wp_delete_post($id, true);
        return ['discarded' => $id];
    }
}

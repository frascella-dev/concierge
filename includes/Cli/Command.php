<?php

/**
 * WP-CLI: run tools, inspect the catalog, manage tokens, and serve MCP over STDIO.
 *
 *     wp concierge tools [--module=<module>] [--enabled]
 *     wp concierge call <tool> [--input=<json>]
 *     wp concierge serve --user=<admin>
 *     wp concierge pause | resume
 *     wp concierge connections | revoke --all | --user=<id>
 *     wp concierge token <name> --user=<login> [--preset=writer] [--expires=90d]
 */

declare(strict_types=1);

namespace Concierge\Cli;

use Concierge\Abilities\Executor;
use Concierge\Abilities\Registry;
use Concierge\Connection;
use Concierge\Mcp\Json;
use Concierge\Mcp\Server;
use Concierge\Settings;
use WP_CLI;

final class Command
{
    /**
     * Lists the tools.
     *
     * ## OPTIONS
     *
     * [--module=<module>]
     * : Only one module.
     *
     * [--enabled]
     * : Only the tools switched on.
     *
     * [--format=<format>]
     * : table, json, csv, count.
     * ---
     * default: table
     * ---
     *
     * @param list<string> $args
     * @param array<string,string> $assoc
     */
    public function tools(array $args, array $assoc): void
    {
        $tools = isset($assoc['enabled']) ? Registry::enabled() : Registry::all();
        $enabled = Registry::enabled();
        $rows = [];
        foreach ($tools as $tool) {
            if (isset($assoc['module']) && $tool->module !== $assoc['module']) {
                continue;
            }
            $rows[] = [
                'name' => $tool->mcp_name(),
                'module' => $tool->module,
                'scope' => $tool->scope,
                'readonly' => $tool->readonly ? 'yes' : '',
                'destructive' => $tool->destructive ? 'yes' : '',
                'enabled' => isset($enabled[$tool->ability]) ? 'yes' : 'no',
            ];
        }
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['name', 'module', 'scope', 'readonly', 'destructive', 'enabled']);
    }

    /**
     * Runs one tool as the --user, through the same policy and log as MCP.
     *
     * ## OPTIONS
     *
     * <tool>
     * : Tool name, e.g. content_list.
     *
     * [--input=<json>]
     * : Arguments as a JSON object.
     *
     * @param list<string> $args
     * @param array<string,string> $assoc
     */
    public function call(array $args, array $assoc): void
    {
        $tool = Registry::find_by_mcp_name($args[0]);
        if ($tool === null) {
            WP_CLI::error('Unknown tool: ' . $args[0]);
        }
        $input = isset($assoc['input']) ? json_decode($assoc['input'], true) : [];
        if (!is_array($input)) {
            WP_CLI::error('--input must be a JSON object.');
        }
        $outcome = Executor::call($tool, $input, Connection::for_current_user('cli'));
        if (!$outcome->ok()) {
            WP_CLI::error($outcome->error()->get_error_message());
        }
        WP_CLI::line((string) wp_json_encode($outcome->result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if ($outcome->changes !== []) {
            WP_CLI::log('Changes: ' . implode(', ', $outcome->changes));
        }
    }

    /**
     * Serves MCP over STDIO (one JSON-RPC message per line), as the --user.
     *
     * For local development: `claude mcp add wp -- wp concierge serve --user=admin --path=/var/www/html`.
     *
     * @param list<string> $args
     * @param array<string,string> $assoc
     */
    public function serve(array $args, array $assoc): void
    {
        if (get_current_user_id() === 0) {
            WP_CLI::error('Pass --user=<login> to choose whose permissions the AI gets.');
        }
        $server = new Server(Connection::for_current_user('cli'), 'stdio');
        // phpcs:disable WordPress.WP.AlternativeFunctions
        $in = fopen('php://stdin', 'r');
        $out = fopen('php://stdout', 'w');
        while ($in && ($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $message = json_decode($line, true);
            if ($message === null && json_last_error() !== JSON_ERROR_NONE) {
                $response = ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']];
            } else {
                [$response] = $server->handle($message);
            }
            if ($response !== null) {
                fwrite($out, Json::encode($response) . "\n");
                fflush($out);
            }
        }
        // phpcs:enable
    }

    /** Pauses all AI access (the kill switch). */
    public function pause(): void
    {
        Settings::update(['enabled' => false]);
        WP_CLI::success('AI access paused.');
    }

    /** Resumes AI access. */
    public function resume(): void
    {
        Settings::update(['enabled' => true]);
        WP_CLI::success('AI access resumed.');
    }

    /**
     * Revokes connections.
     *
     * ## OPTIONS
     *
     * [--all]
     * : Every connection of every user.
     *
     * [--user=<id>]
     * : The connections of one user (a user id).
     *
     * @param list<string> $args
     * @param array<string,string> $assoc
     */
    public function revoke(array $args, array $assoc): void
    {
        if (isset($assoc['all'])) {
            $count = \Concierge\OAuth\Grants::revoke_all();
        } elseif (isset($assoc['user'])) {
            $count = \Concierge\OAuth\Grants::revoke_all((int) $assoc['user']);
        } else {
            WP_CLI::error('Pass --all or --user=<id>.');
            return;
        }
        WP_CLI::success(sprintf('%d connections revoked.', $count));
    }

    /**
     * Lists active connections.
     *
     * [--format=<format>]
     * : table, json, csv.
     * ---
     * default: table
     * ---
     *
     * @param list<string> $args
     * @param array<string,string> $assoc
     */
    public function connections(array $args, array $assoc): void
    {
        $rows = array_map(static fn (array $g) => [
            'id' => $g['id'],
            'user' => $g['user_id'],
            'app' => $g['client_name'],
            'type' => $g['type'],
            'scopes' => implode(' ', $g['scopes']),
            'last_used' => $g['last_used_at'] ?? '',
            'expires' => $g['expires_at'] ?? 'never',
        ], \Concierge\OAuth\Grants::for_user());
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['id', 'user', 'app', 'type', 'scopes', 'last_used', 'expires']);
    }

    /**
     * Creates a personal token for the --user and prints it once.
     *
     * ## OPTIONS
     *
     * <name>
     * : What the token is for.
     *
     * [--preset=<preset>]
     * : read, writer, manager or admin.
     * ---
     * default: writer
     * ---
     *
     * [--expires=<lifetime>]
     * : 30d, 90d, 1y or never.
     * ---
     * default: 90d
     * ---
     *
     * @param list<string> $args
     * @param array<string,string> $assoc
     */
    public function token(array $args, array $assoc): void
    {
        $user = get_current_user_id();
        if ($user === 0) {
            WP_CLI::error('Pass --user=<login>.');
        }
        WP_CLI::line(\Concierge\Admin\Profile::create_token($user, $args[0], $assoc['preset'] ?? 'writer', $assoc['expires'] ?? '90d'));
    }

    /**
     * Prints the tool reference as Markdown (docs/tools.md is generated with it).
     *
     * @param list<string> $args
     * @param array<string,string> $assoc
     */
    public function docs(array $args, array $assoc): void
    {
        $modules = Registry::modules();
        $by_module = [];
        foreach (Registry::all() as $tool) {
            if (!$tool->third_party) {
                $by_module[$tool->module][] = $tool;
            }
        }
        $out = "# Tools\n\nGenerated by `wp concierge docs`. Every tool is also a WordPress Ability named `concierge/<name-with-dashes>`.\n\n";
        $out .= "Hints: **read-only** never changes anything; **destructive** may remove or overwrite; others create or change, and are logged with undo where possible.\n";
        foreach ($by_module as $module => $tools) {
            $meta = $modules[$module] ?? ['label' => $module, 'description' => '', 'group' => ''];
            $out .= "\n## " . $meta['label'] . "\n\n" . $meta['description'] . ($meta['group'] === 'integration' ? ' *(when the plugin is active)*' : '') . "\n";
            foreach ($tools as $tool) {
                $hint = $tool->readonly ? 'read-only' : ($tool->destructive ? 'destructive' : 'writes');
                $out .= "\n### `" . $tool->mcp_name() . "` — " . $tool->label . "\n\n" . $tool->description . "\n\n";
                $out .= '*Scope:* `' . $tool->scope . '` · *' . $hint . "*\n";
                $props = (array) ($tool->input['properties'] ?? []);
                if ($props !== []) {
                    $required = (array) ($tool->input['required'] ?? []);
                    $out .= "\n| Argument | Type | |\n|---|---|---|\n";
                    foreach ($props as $name => $prop) {
                        $type = is_array($prop['type'] ?? null) ? implode('|', $prop['type']) : (string) ($prop['type'] ?? '');
                        if (isset($prop['enum'])) {
                            $type .= ': ' . implode(', ', array_map('strval', $prop['enum']));
                        }
                        $note = trim((in_array($name, $required, true) ? '**required** ' : '') . (string) ($prop['description'] ?? '') . (array_key_exists('default', $prop) && !is_array($prop['default']) ? ' Default: `' . var_export($prop['default'], true) . '`.' : ''));
                        $out .= '| `' . $name . '` | ' . str_replace('|', '\\|', $type) . ' | ' . str_replace(['|', "\n"], ['\\|', ' '], $note) . " |\n";
                    }
                }
            }
        }
        WP_CLI::line($out);
    }
}

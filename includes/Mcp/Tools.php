<?php

/**
 * tools/list and tools/call.
 *
 * A connection sees the tools it could run: switched on, within its scopes and its user's
 * capabilities. A tool that exists but is switched off still answers a call, with the
 * reason, so the AI can tell the person what to enable.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

use Concierge\Abilities\Executor;
use Concierge\Abilities\Registry;
use Concierge\Abilities\Tool;
use Concierge\Connection;
use Concierge\Policy\Confirm;
use Concierge\Settings;

final class Tools
{
    /** Modules offered directly in hybrid mode; the rest go through the gateway. */
    public const HYBRID_DIRECT = ['site', 'content', 'blocks', 'media'];

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function list(array $params, Negotiated $negotiated, Connection $connection): array
    {
        $exposure = (string) Settings::get('exposure');
        $entries = [];
        foreach (self::visible($connection) as $tool) {
            if ($exposure === 'gateway' || ($exposure === 'hybrid' && !in_array($tool->module, self::HYBRID_DIRECT, true))) {
                continue;
            }
            $entries[] = ToolMapper::describe($tool, $negotiated);
        }
        if ($exposure !== 'direct') {
            foreach (Gateway::tools() as $tool) {
                $entries[] = ToolMapper::describe($tool, $negotiated);
            }
        }

        /** Tools per tools/list page; 0 sends them all at once. */
        $size = (int) apply_filters('concierge_tools_page_size', 0);
        if ($size <= 0) {
            return ['tools' => $entries];
        }
        $offset = 0;
        if (isset($params['cursor'])) {
            $decoded = base64_decode((string) $params['cursor'], true);
            if ($decoded === false || !ctype_digit($decoded)) {
                throw new RpcError(RpcError::INVALID_PARAMS, 'Invalid cursor', null, $negotiated->modern ? 400 : 200);
            }
            $offset = (int) $decoded;
        }
        $page = ['tools' => array_slice($entries, $offset, $size)];
        if ($offset + $size < count($entries)) {
            $page['nextCursor'] = base64_encode((string) ($offset + $size));
        }
        return $page;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function call(array $params, Negotiated $negotiated, Connection $connection): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name) || $name === '') {
            throw new RpcError(RpcError::INVALID_PARAMS, 'tools/call needs a tool name', null, $negotiated->modern ? 400 : 200);
        }
        if (!is_array($arguments)) {
            throw new RpcError(RpcError::INVALID_PARAMS, 'arguments must be an object', null, $negotiated->modern ? 400 : 200);
        }

        if (Settings::get('exposure') !== 'direct' && Gateway::is_gateway($name)) {
            return Gateway::call($name, $arguments, $params, $negotiated, $connection);
        }

        $tool = Registry::find_by_mcp_name($name);
        if ($tool === null) {
            throw new RpcError(RpcError::INVALID_PARAMS, 'Unknown tool: ' . $name, null, $negotiated->modern ? 400 : 200);
        }
        return self::run($tool, $arguments, $params, $negotiated, $connection);
    }

    /**
     * @param array<string,mixed> $arguments
     * @param array<string,mixed> $params the whole tools/call params (MRTR fields)
     * @return array<string,mixed>
     */
    public static function run(Tool $tool, array $arguments, array $params, Negotiated $negotiated, Connection $connection): array
    {
        $pending = Confirm::check($tool, $arguments, $params, $negotiated, $connection);
        if ($pending !== null) {
            return $pending;
        }
        $outcome = Executor::call($tool, $arguments, $connection);
        return ToolMapper::result($outcome, $negotiated);
    }

    /** @return list<Tool> */
    public static function visible(Connection $connection): array
    {
        $out = [];
        foreach (Registry::enabled() as $tool) {
            if (!$connection->allows($tool->scope)) {
                continue;
            }
            if ($tool->module === 'developer' && !current_user_can('manage_options')) {
                continue;
            }
            if ($tool->can([]) !== true) {
                continue;
            }
            $out[] = $tool;
        }
        return $out;
    }
}

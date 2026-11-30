<?php

/**
 * Gateway mode: three tools that find, describe and run every other tool.
 *
 * For clients that cope badly with long tool lists, or to keep the context small: the AI
 * searches the catalog, reads one tool's schema, and runs it. The policy, the log and the
 * undo are the same as for a direct call.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

use Concierge\Abilities\Registry;
use Concierge\Abilities\Tool;
use Concierge\Connection;
use Concierge\Settings;

final class Gateway
{
    public const NAMES = ['find_tools', 'describe_tool', 'run_tool'];

    public static function is_gateway(string $name): bool
    {
        return in_array($name, self::NAMES, true);
    }

    /** @return list<Tool> */
    public static function tools(): array
    {
        $noop = static fn () => null;
        return [
            new Tool(
                ability: 'concierge/find-tools',
                module: 'gateway',
                label: 'Find tools',
                description: 'Search this WordPress site\'s tools by keyword or module (content, media, seo, woocommerce…). Returns names and one-line descriptions. Then call describe_tool for the arguments and run_tool to run it.',
                scope: 'content:read',
                input: ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Words to look for in names and descriptions.'],
                    'module' => ['type' => 'string', 'description' => 'Only this module.'],
                ], 'additionalProperties' => false],
                output: null,
                execute: \Closure::fromCallable($noop),
                capability: 'read',
                readonly: true,
                destructive: false,
                idempotent: true,
                open_world: false,
            ),
            new Tool(
                ability: 'concierge/describe-tool',
                module: 'gateway',
                label: 'Describe a tool',
                description: 'The full description and input schema of one tool found with find_tools.',
                scope: 'content:read',
                input: ['type' => 'object', 'properties' => [
                    'name' => ['type' => 'string'],
                ], 'required' => ['name'], 'additionalProperties' => false],
                output: null,
                execute: \Closure::fromCallable($noop),
                capability: 'read',
                readonly: true,
                destructive: false,
                idempotent: true,
                open_world: false,
            ),
            new Tool(
                ability: 'concierge/run-tool',
                module: 'gateway',
                label: 'Run a tool',
                description: 'Runs one tool by name with its arguments (see describe_tool). Changes are logged and can be undone with change_revert.',
                scope: 'content:read',
                input: ['type' => 'object', 'properties' => [
                    'name' => ['type' => 'string'],
                    'arguments' => ['type' => 'object'],
                ], 'required' => ['name'], 'additionalProperties' => false],
                output: null,
                execute: \Closure::fromCallable($noop),
                capability: 'read',
                readonly: false,
                destructive: true,
                idempotent: false,
                open_world: false,
            ),
        ];
    }

    /**
     * @param array<string,mixed> $arguments
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function call(string $name, array $arguments, array $params, Negotiated $negotiated, Connection $connection): array
    {
        $hidden_direct = Settings::get('exposure') === 'hybrid' ? Tools::HYBRID_DIRECT : [];
        $tools = array_filter(Tools::visible($connection), static fn (Tool $t) => !in_array($t->module, $hidden_direct, true));

        if ($name === 'find_tools') {
            $query = mb_strtolower(trim((string) ($arguments['query'] ?? '')));
            $module = (string) ($arguments['module'] ?? '');
            $found = [];
            foreach ($tools as $tool) {
                if ($module !== '' && $tool->module !== $module) {
                    continue;
                }
                $haystack = mb_strtolower($tool->mcp_name() . ' ' . $tool->label . ' ' . $tool->description);
                if ($query !== '' && !self::matches($haystack, $query)) {
                    continue;
                }
                $found[] = [
                    'name' => $tool->mcp_name(),
                    'module' => $tool->module,
                    'title' => $tool->label,
                    'summary' => self::first_sentence($tool->description),
                    'readOnly' => $tool->readonly,
                ];
            }
            return self::ok(['tools' => $found, 'modules' => array_values(array_unique(array_map(static fn (Tool $t) => $t->module, $tools)))], $negotiated);
        }

        $target = (string) ($arguments['name'] ?? '');
        $tool = null;
        foreach ($tools as $candidate) {
            if ($candidate->mcp_name() === $target) {
                $tool = $candidate;
                break;
            }
        }
        if ($tool === null) {
            return ToolMapper::error_result(new \WP_Error('unknown_tool', sprintf('No tool named "%s" is available to this connection. Use find_tools to search.', $target)));
        }

        if ($name === 'describe_tool') {
            return self::ok(ToolMapper::describe($tool, new Negotiated('2025-11-25', false)), $negotiated);
        }

        $inner = is_array($arguments['arguments'] ?? null) ? $arguments['arguments'] : [];
        return Tools::run($tool, $inner, $params, $negotiated, $connection);
    }

    private static function matches(string $haystack, string $query): bool
    {
        foreach (preg_split('/\s+/', $query) ?: [] as $word) {
            if ($word !== '' && !str_contains($haystack, $word)) {
                return false;
            }
        }
        return true;
    }

    private static function first_sentence(string $text): string
    {
        $cut = preg_split('/(?<=[.!?])\s/', $text, 2);
        return $cut ? $cut[0] : $text;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function ok(array $data, Negotiated $negotiated): array
    {
        $result = ['content' => [['type' => 'text', 'text' => Json::encode($data)]]];
        if ($negotiated->since('2025-06-18')) {
            $result['structuredContent'] = $data;
        }
        $result['isError'] = false;
        return $result;
    }
}

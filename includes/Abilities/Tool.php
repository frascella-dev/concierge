<?php

/**
 * One tool: what the AI sees (name, description, schemas, hints) and what runs.
 *
 * Concierge's own tools are declared as arrays in modules/*.php and registered as
 * WordPress Abilities (concierge/<name>); abilities that other plugins publish are
 * wrapped in the same class, so the MCP layer sees a single kind of thing.
 */

declare(strict_types=1);

namespace Concierge\Abilities;

final class Tool
{
    /**
     * @param array<string,mixed>      $input  JSON Schema of the arguments (type object).
     * @param array<string,mixed>|null $output JSON Schema of the result, when stable enough to publish.
     * @param \Closure|string          $capability A WordPress capability, or fn(array $input): bool|\WP_Error.
     */
    public function __construct(
        public readonly string $ability,
        public readonly string $module,
        public readonly string $label,
        public readonly string $description,
        public readonly string $scope,
        public readonly array $input,
        public readonly ?array $output,
        public readonly ?\Closure $execute,
        public readonly \Closure|string $capability,
        public readonly bool $readonly,
        public readonly bool $destructive,
        public readonly bool $idempotent,
        public readonly bool $open_world,
        public readonly bool $third_party = false,
        public readonly int $order = 0,
    ) {
    }

    /** @param array<string,mixed> $def */
    public static function define(string $module, string $name, array $def, int $order = 0): self
    {
        $readonly = (bool) ($def['readonly'] ?? false);
        $input = $def['input'] ?? [];
        $schema = [
            'type' => 'object',
            'properties' => $input === [] ? new \stdClass() : $input,
            'additionalProperties' => false,
        ];
        if (!empty($def['required'])) {
            $schema['required'] = array_values($def['required']);
        }
        return new self(
            ability: 'concierge/' . $name,
            module: $module,
            label: (string) $def['label'],
            description: (string) $def['description'],
            scope: (string) ($def['scope'] ?? ($readonly ? 'content:read' : 'content:write')),
            input: $schema,
            output: $def['output'] ?? null,
            execute: $def['execute'] instanceof \Closure ? $def['execute'] : \Closure::fromCallable($def['execute']),
            capability: $def['capability'] ?? 'read',
            readonly: $readonly,
            destructive: (bool) ($def['destructive'] ?? false),
            idempotent: (bool) ($def['idempotent'] ?? $readonly),
            open_world: (bool) ($def['open_world'] ?? false),
            order: $order,
        );
    }

    /** concierge/content-list → content_list; other-plugin/do-thing → other-plugin_do_thing. */
    public function mcp_name(): string
    {
        if (!$this->third_party) {
            return str_replace('-', '_', substr($this->ability, strlen('concierge/')));
        }
        return str_replace(['/', '-'], ['__', '_'], $this->ability);
    }

    /** The name without the namespace: what Settings::disabled_tools lists. */
    public function short_name(): string
    {
        return $this->third_party ? $this->ability : substr($this->ability, strlen('concierge/'));
    }

    public function can(array $input = []): bool|\WP_Error
    {
        if (is_string($this->capability)) {
            return current_user_can($this->capability);
        }
        return ($this->capability)($input);
    }
}

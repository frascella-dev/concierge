<?php

/**
 * Runs a tool: the gate, the ability, the audit log, the change set. Every channel (MCP,
 * WP-CLI, the admin's tool runner, the Abilities REST API) comes through here.
 */

declare(strict_types=1);

namespace Concierge\Abilities;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Logger;
use Concierge\Connection;
use Concierge\Policy\Gate;
use Concierge\Policy\RateLimiter;
use WP_Error;

final class Executor
{
    private static int $depth = 0;

    /** @param array<string,mixed> $input */
    public static function call(Tool $tool, array $input, Connection $connection): Outcome
    {
        $started = microtime(true);
        $previous = Connection::current();
        $previous_user = get_current_user_id();
        Connection::set_current($connection);
        if ($connection->user_id !== $previous_user) {
            wp_set_current_user($connection->user_id);
        }
        ChangeSet::begin();
        $status = 'ok';

        try {
            $allowed = Gate::check($tool, $connection, $input);
            if (is_wp_error($allowed)) {
                $status = 'denied';
                $result = $allowed;
            } else {
                $limited = RateLimiter::hit($connection);
                if (is_wp_error($limited)) {
                    $status = 'denied';
                    $result = $limited;
                } else {
                    /** Fires before a tool runs, after it was allowed. */
                    do_action('concierge_before_tool', $tool, $input, $connection);
                    $result = self::run($tool, $input);
                }
            }
        } catch (\Throwable $e) {
            $result = new WP_Error('tool_exception', $e->getMessage());
        } finally {
            // Internal failures (exceptions, PHP errors) can reveal paths and queries: the
            // client gets a plain message, the activity log keeps the detail.
            if (isset($result) && is_wp_error($result) && ($result->get_error_code() === 'tool_exception' || str_contains($result->get_error_message(), 'threw an exception'))) {
                $result = new WP_Error('tool_exception', 'The tool failed unexpectedly. The site owner can see the details in Concierge → Activity.', ['detail' => $result->get_error_message()]);
            }
            Connection::set_current($previous);
            if ($connection->user_id !== $previous_user) {
                wp_set_current_user($previous_user);
            }
        }

        if (is_wp_error($result) && $status === 'ok') {
            $status = 'error';
        }
        $duration = (int) round((microtime(true) - $started) * 1000);
        $log_id = Logger::record($tool, $connection, $input, $status, is_wp_error($result) ? $result : null, $duration);
        $changes = ChangeSet::commit($log_id);

        $outcome = new Outcome($result, $log_id, $changes);

        /** Fires after every tool call, allowed or not. */
        do_action('concierge_tool_called', $tool, $input, $outcome, $connection);
        return $outcome;
    }

    /**
     * The ability's execute callback for Concierge's own tools. Inside Executor::call it
     * runs the tool; called from elsewhere (the Abilities REST API, another plugin's code)
     * it goes through call() first, so the policy and the log apply there too.
     *
     * @param array<string,mixed> $input
     */
    public static function from_ability(Tool $tool, array $input): mixed
    {
        if (self::$depth > 0) {
            return ($tool->execute)(self::with_defaults($tool->input, $input));
        }
        if (get_current_user_id() === 0) {
            return new WP_Error('concierge_forbidden', __('Sign in first.', 'concierge'));
        }
        $outcome = self::call($tool, $input, Connection::for_current_user('rest'));
        return $outcome->result;
    }

    /** @param array<string,mixed> $input */
    private static function run(Tool $tool, array $input): mixed
    {
        $ability = function_exists('wp_get_ability') ? wp_get_ability($tool->ability) : null;
        if (!$ability) {
            return new WP_Error('tool_missing', sprintf('Tool %s is not registered.', $tool->mcp_name()));
        }
        $payload = $input;
        if ($tool->third_party) {
            $schema = $ability->get_input_schema();
            if ($schema === []) {
                $payload = null;
            } elseif (($schema['type'] ?? '') !== 'object') {
                $payload = $input['input'] ?? null;
            }
        }
        self::$depth++;
        try {
            return $ability->execute($payload);
        } finally {
            self::$depth--;
        }
    }

    /**
     * Applies the schema's top-level defaults to missing arguments: WordPress validates the
     * input against the schema but does not fill defaults in.
     *
     * @param array<string,mixed> $schema
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function with_defaults(array $schema, array $input): array
    {
        $properties = $schema['properties'] ?? [];
        if (!is_array($properties)) {
            return $input;
        }
        foreach ($properties as $key => $property) {
            if (!array_key_exists($key, $input) && is_array($property) && array_key_exists('default', $property)) {
                $input[$key] = $property['default'];
            }
        }
        return $input;
    }

    public static function running(): bool
    {
        return self::$depth > 0;
    }
}

<?php

/**
 * Whether a connection may run a tool, decided before anything runs.
 *
 * Effective permission = the connection's scopes ∩ the user's capabilities ∩ the site's
 * policy (kill switch, roles allowed to connect, modules and tools switched on). Every
 * refusal says why, in words an AI can relay to the person.
 */

declare(strict_types=1);

namespace Concierge\Policy;

use Concierge\Abilities\Registry;
use Concierge\Abilities\Tool;
use Concierge\Connection;
use Concierge\Settings;
use WP_Error;

final class Gate
{
    /** @param array<string,mixed> $input */
    public static function check(Tool $tool, Connection $connection, array $input): bool|WP_Error
    {
        if (!Settings::get('enabled')) {
            return new WP_Error('concierge_paused', __('AI access to this site is paused by an administrator.', 'concierge'), ['status' => 503]);
        }
        if ($connection->channel !== 'cli' && !Access::user_can_connect($connection->user_id)) {
            return new WP_Error('concierge_role_not_allowed', __('Your WordPress role is not allowed to use AI connections on this site.', 'concierge'), ['status' => 403]);
        }
        if (!isset(Registry::enabled()[$tool->ability])) {
            return new WP_Error('concierge_tool_disabled', sprintf(
                /* translators: %s: tool name */
                __('The tool "%s" is switched off on this site. An administrator can enable it in Concierge → Tools.', 'concierge'),
                $tool->mcp_name()
            ), ['status' => 403]);
        }
        if (!$connection->allows($tool->scope)) {
            return new WP_Error('insufficient_scope', sprintf(
                /* translators: %s: OAuth scope */
                __('This connection was not granted the "%s" permission. Reconnect and allow it on the consent screen.', 'concierge'),
                $tool->scope
            ), ['status' => 403, 'scope' => $tool->scope]);
        }
        // Arguments are checked before permissions, so a typo reads as a typo, not as a refusal.
        $valid = rest_validate_value_from_schema($input, $tool->input, 'arguments');
        if (is_wp_error($valid)) {
            return new WP_Error('invalid_arguments', $valid->get_error_message(), ['status' => 400]);
        }
        if ($tool->module === 'developer' && !current_user_can('manage_options')) {
            return new WP_Error('concierge_forbidden', __('Developer tools are for administrators only.', 'concierge'), ['status' => 403]);
        }
        $can = $tool->can($input);
        if (is_wp_error($can)) {
            return $can;
        }
        if ($can !== true) {
            return new WP_Error('concierge_forbidden', sprintf(
                /* translators: %s: tool name */
                __('Your WordPress account does not have permission to use "%s".', 'concierge'),
                $tool->mcp_name()
            ), ['status' => 403]);
        }
        return true;
    }
}

<?php

/**
 * A Tool as each protocol revision describes it, and an Outcome as a tools/call result.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

use Concierge\Abilities\Outcome;
use Concierge\Abilities\Tool;

final class ToolMapper
{
    /** @return array<string,mixed> */
    public static function describe(Tool $tool, Negotiated $negotiated): array
    {
        $out = ['name' => $tool->mcp_name()];
        if ($negotiated->since('2025-06-18')) {
            $out['title'] = $tool->label;
        }
        $out['description'] = $tool->description;
        $out['inputSchema'] = Json::schema($tool->input);
        if ($negotiated->since('2025-06-18') && $tool->output !== null
            && ($negotiated->modern || ($tool->output['type'] ?? '') === 'object')) {
            $out['outputSchema'] = Json::schema($tool->output);
        }
        if ($negotiated->since('2025-03-26')) {
            $out['annotations'] = [
                'title' => $tool->label,
                'readOnlyHint' => $tool->readonly,
                'destructiveHint' => !$tool->readonly && $tool->destructive,
                'idempotentHint' => $tool->idempotent,
                'openWorldHint' => $tool->open_world,
            ];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function result(Outcome $outcome, Negotiated $negotiated): array
    {
        $error = $outcome->error();
        if ($error !== null) {
            return self::error_result($error);
        }

        $data = $outcome->result;
        $json = Json::encode($data);
        /** The largest tool result, in characters, sent to a client (Claude reads up to ~150k). */
        $max = (int) apply_filters('concierge_max_result_chars', 120000);
        if (strlen($json) > $max) {
            return self::error_result(new \WP_Error('result_too_large', sprintf(
                'The result is too large (%d characters, the limit is %d). Ask for less: a smaller limit, a later page, fewer fields, or a summary format.',
                strlen($json),
                $max
            )));
        }

        $result = ['content' => [['type' => 'text', 'text' => $json]]];
        if ($negotiated->since('2025-06-18') && ($negotiated->modern || Json::is_object_like($data))) {
            $result['structuredContent'] = $data === [] ? new \stdClass() : $data;
        }
        if ($outcome->changes !== []) {
            $result['content'][] = ['type' => 'text', 'text' => sprintf(
                'Recorded as change %s in the site\'s activity log. To undo, call change_revert with that id.',
                implode(', ', array_map(static fn ($id) => '#' . $id, $outcome->changes))
            )];
            $result['_meta'] = ['concierge/changes' => $outcome->changes, 'concierge/log' => $outcome->log_id];
        }
        $result['isError'] = false;
        return $result;
    }

    /** @return array<string,mixed> */
    public static function error_result(\WP_Error $error): array
    {
        $messages = $error->get_error_messages();
        $text = 'Error: ' . implode(' ', array_unique($messages));
        $data = $error->get_error_data();
        if (is_array($data) && !empty($data['hint'])) {
            $text .= "\nHint: " . $data['hint'];
        }
        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => true,
        ];
    }
}

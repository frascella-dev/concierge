<?php

/**
 * Asks the person before a destructive tool runs, when the client can ask.
 *
 * On 2026-07-28 with a client that declared `elicitation`, a destructive call first answers
 * `input_required` with a yes/no form; the client retries with the answer and the signed
 * requestState. The state is bound to the tool, the arguments, the user and ten minutes,
 * so it cannot approve anything else. Clients that cannot ask rely on their own
 * confirmation of write tools (Claude and ChatGPT both have one).
 */

declare(strict_types=1);

namespace Concierge\Policy;

use Concierge\Abilities\Tool;
use Concierge\Connection;
use Concierge\Mcp\Json;
use Concierge\Mcp\Negotiated;
use Concierge\Mcp\ToolMapper;
use Concierge\Settings;

final class Confirm
{
    private const KEY = 'confirm';
    private const TTL = 600;

    /**
     * @param array<string,mixed> $arguments
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null a result to send instead of running, or null to run
     */
    public static function check(Tool $tool, array $arguments, array $params, Negotiated $negotiated, Connection $connection): ?array
    {
        if (!$tool->destructive || !Settings::get('confirm_destructive') || !$negotiated->modern
            || !array_key_exists('elicitation', $negotiated->client_capabilities)) {
            return null;
        }

        $state = is_string($params['requestState'] ?? null) ? $params['requestState'] : null;
        $answer = $params['inputResponses'][self::KEY] ?? null;
        if ($state !== null && is_array($answer) && self::verify($state, $tool, $arguments, $connection)) {
            $action = $answer['action'] ?? '';
            if ($action === 'accept' && !empty($answer['content']['confirm'])) {
                return null;
            }
            return ToolMapper::error_result(new \WP_Error('declined', __('The person did not confirm this action, so nothing was changed.', 'concierge')));
        }

        return [
            'resultType' => 'input_required',
            'inputRequests' => [
                self::KEY => [
                    'method' => 'elicitation/create',
                    'params' => [
                        'mode' => 'form',
                        'message' => sprintf(
                            /* translators: 1: tool title, 2: site name */
                            __('Confirm on %2$s: %1$s', 'concierge'),
                            $tool->label,
                            wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
                        ) . "\n" . self::summary($arguments),
                        'requestedSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'confirm' => [
                                    'type' => 'boolean',
                                    'title' => __('Go ahead', 'concierge'),
                                    'description' => __('This cannot always be undone.', 'concierge'),
                                ],
                            ],
                            'required' => ['confirm'],
                        ],
                    ],
                ],
            ],
            'requestState' => self::sign($tool, $arguments, $connection),
        ];
    }

    /** @param array<string,mixed> $arguments */
    private static function sign(Tool $tool, array $arguments, Connection $connection): string
    {
        $payload = rtrim(strtr(base64_encode(Json::encode([
            't' => $tool->ability,
            'a' => hash('sha256', Json::encode($arguments)),
            'u' => $connection->user_id,
            'g' => $connection->grant_id,
            'e' => time() + self::TTL,
        ])), '+/', '-_'), '=');
        return $payload . '.' . hash_hmac('sha256', $payload, wp_salt('auth') . 'concierge-confirm');
    }

    /** @param array<string,mixed> $arguments */
    private static function verify(string $state, Tool $tool, array $arguments, Connection $connection): bool
    {
        [$payload, $mac] = array_pad(explode('.', $state, 2), 2, '');
        if (!hash_equals(hash_hmac('sha256', $payload, wp_salt('auth') . 'concierge-confirm'), $mac)) {
            return false;
        }
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        return is_array($data)
            && ($data['t'] ?? '') === $tool->ability
            && ($data['a'] ?? '') === hash('sha256', Json::encode($arguments))
            && (int) ($data['u'] ?? 0) === $connection->user_id
            && (int) ($data['g'] ?? -1) === $connection->grant_id
            && (int) ($data['e'] ?? 0) >= time();
    }

    /** @param array<string,mixed> $arguments */
    private static function summary(array $arguments): string
    {
        $lines = [];
        foreach ($arguments as $key => $value) {
            $text = is_scalar($value) ? (string) $value : Json::encode($value);
            $lines[] = $key . ': ' . (mb_strlen($text) > 120 ? mb_substr($text, 0, 120) . '…' : $text);
            if (count($lines) >= 8) {
                break;
            }
        }
        return implode("\n", $lines);
    }
}

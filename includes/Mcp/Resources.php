<?php

/**
 * Resources: the site's brief and overview, and any content item by id, as documents a
 * client can attach to a conversation.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

use Concierge\Connection;
use Concierge\Content\Format;
use Concierge\Content\Posts;
use Concierge\Settings;
use Concierge\Site\Overview;

final class Resources
{
    /** @return array<string,mixed> */
    public static function list(Negotiated $negotiated, Connection $connection): array
    {
        if (!$connection->allows('content:read')) {
            return ['resources' => []];
        }
        $resources = [
            [
                'uri' => 'concierge://site/overview',
                'name' => 'site-overview',
                'title' => 'Site overview',
                'description' => 'What this WordPress site is: content types, theme, languages, rules.',
                'mimeType' => 'application/json',
            ],
        ];
        if (trim((string) Settings::get('brief')) !== '') {
            $resources[] = [
                'uri' => 'concierge://site/brief',
                'name' => 'site-brief',
                'title' => 'Site brief',
                'description' => 'The owner\'s rules for AI on this site: voice, language, what to avoid.',
                'mimeType' => 'text/markdown',
            ];
        }
        if (!$negotiated->since('2025-06-18')) {
            foreach ($resources as &$resource) {
                unset($resource['title']);
            }
        }
        return ['resources' => $resources];
    }

    /** @return array<string,mixed> */
    public static function templates(Negotiated $negotiated): array
    {
        $template = [
            'uriTemplate' => 'concierge://content/{id}',
            'name' => 'content',
            'title' => 'Content item',
            'description' => 'A post, page or other item by id, as Markdown.',
            'mimeType' => 'text/markdown',
        ];
        if (!$negotiated->since('2025-06-18')) {
            unset($template['title']);
        }
        return ['resourceTemplates' => [$template]];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function read(array $params, Negotiated $negotiated, Connection $connection): array
    {
        $uri = is_string($params['uri'] ?? null) ? $params['uri'] : '';
        $not_found = static fn () => new RpcError(
            $negotiated->modern ? RpcError::INVALID_PARAMS : -32002,
            'Resource not found',
            ['uri' => $uri],
            $negotiated->modern ? 400 : 200
        );
        if (!$connection->allows('content:read') || !\Concierge\Policy\Access::user_can_connect($connection->user_id)) {
            throw $not_found();
        }

        if ($uri === 'concierge://site/overview') {
            Connection::set_current($connection);
            $text = Json::encode(Overview::build(['site', 'content', 'theme', 'languages', 'rules']));
            Connection::set_current(null);
            return ['contents' => [['uri' => $uri, 'mimeType' => 'application/json', 'text' => $text]]];
        }
        if ($uri === 'concierge://site/brief') {
            return ['contents' => [['uri' => $uri, 'mimeType' => 'text/markdown', 'text' => (string) Settings::get('brief')]]];
        }
        if (preg_match('#^concierge://content/(\d+)$#', $uri, $m)) {
            // The same limits as the content tools: module on, content type allowed.
            if (!Settings::module_enabled('content')) {
                throw $not_found();
            }
            $post = Posts::find((int) $m[1], 'read_post');
            if (is_wp_error($post) || !\Concierge\Policy\Guard::post_type_allowed($post->post_type)) {
                throw $not_found();
            }
            $text = '# ' . html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8') . "\n\n" . Format::output($post->post_content, 'markdown');
            return ['contents' => [['uri' => $uri, 'mimeType' => 'text/markdown', 'text' => $text]]];
        }
        throw $not_found();
    }
}

<?php

/**
 * The site as a whole: what it is, how healthy, search across it, and the activity log
 * with undo.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Audit\Logger;
use Concierge\Audit\Revert;
use Concierge\Connection;
use Concierge\Content\Languages;
use Concierge\Content\Posts;
use Concierge\Content\Format;
use Concierge\Mcp\Tools;
use Concierge\Settings;
use Concierge\Site\Overview;

return [
    'site-info' => [
        'label' => 'Site overview',
        'description' => 'Start here. The site\'s name, address, language, theme, content types and taxonomies, languages, active integrations, the tools and permissions this connection has, and the owner\'s rules for AI.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'read',
        'input' => [
            'sections' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['site', 'you', 'content', 'theme', 'plugins', 'languages', 'rules', 'tools']], 'description' => 'Only these sections (default: all).'],
        ],
        'execute' => static fn (array $in): array => Overview::build((array) ($in['sections'] ?? [])),
    ],

    'site-health' => [
        'label' => 'Site health',
        'description' => 'Runs WordPress\'s Site Health checks (security, performance, configuration) and returns what needs attention, with WordPress, PHP, database and server versions.',
        'readonly' => true,
        'scope' => 'site:manage',
        'capability' => 'view_site_health_checks',
        'execute' => static fn (array $in): array => Overview::health(),
    ],

    'search' => [
        'label' => 'Search the site',
        'description' => 'Full-text search across all content types the connection can read. Returns ids, titles and links; read one with fetch or content_get.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'read',
        'input' => [
            'query' => ['type' => 'string', 'minLength' => 1],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10],
        ],
        'required' => ['query'],
        'output' => [
            'type' => 'object',
            'properties' => [
                'results' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'url' => ['type' => 'string'],
                    'type' => ['type' => 'string'], 'snippet' => ['type' => 'string'],
                ], 'required' => ['id', 'title', 'url']]],
            ],
            'required' => ['results'],
        ],
        'execute' => static function (array $in): array {
            $query = new WP_Query([
                's' => $in['query'],
                'post_type' => array_keys(Posts::types()),
                'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
                'posts_per_page' => $in['limit'],
                'perm' => 'readable',
                'lang' => '',
            ]);
            $results = [];
            foreach ($query->posts as $post) {
                $text = wp_strip_all_tags($post->post_excerpt ?: strip_shortcodes($post->post_content));
                $results[] = [
                    'id' => (string) $post->ID,
                    'title' => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
                    'url' => (string) get_permalink($post),
                    'type' => $post->post_type,
                    'snippet' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 200),
                ];
            }
            return ['results' => $results];
        },
    ],

    'fetch' => [
        'label' => 'Fetch a document',
        'description' => 'The full text of one search result (by its id), as Markdown, with its link and details.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'read',
        'input' => ['id' => ['type' => 'string', 'description' => 'An id from search.']],
        'required' => ['id'],
        'output' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'text' => ['type' => 'string'],
                'url' => ['type' => 'string'], 'metadata' => ['type' => 'object'],
            ],
            'required' => ['id', 'title', 'text', 'url'],
        ],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'read_post');
            if (is_wp_error($post)) {
                return $post;
            }
            return [
                'id' => (string) $post->ID,
                'title' => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
                'text' => Format::output($post->post_content, 'markdown'),
                'url' => (string) get_permalink($post),
                'metadata' => array_filter([
                    'type' => $post->post_type,
                    'status' => $post->post_status,
                    'date' => mysql_to_rfc3339($post->post_date),
                    'modified' => mysql_to_rfc3339($post->post_modified),
                    'author' => get_the_author_meta('display_name', (int) $post->post_author),
                    'language' => Languages::of_post($post->ID),
                ]),
            ];
        },
    ],

    'activity-list' => [
        'label' => 'Recent AI activity',
        'description' => 'What AI connections did on this site, newest first: tool, outcome, the objects touched, and the change ids that change_revert can undo. Without manage_options you see your own calls only.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'read',
        'input' => [
            'tool' => ['type' => 'string'],
            'object' => ['type' => 'string', 'description' => 'Only calls that touched this object, e.g. "post:42".'],
            'status' => ['type' => 'string', 'enum' => ['ok', 'error', 'denied']],
            'mine' => ['type' => 'boolean', 'default' => false, 'description' => 'Only this connection\'s calls.'],
        ] + Concierge\Abilities\Schema::paging(20, 100),
        'execute' => static function (array $in): array {
            $filters = array_intersect_key($in, array_flip(['tool', 'object', 'status', 'page', 'per_page']));
            $connection = Connection::current();
            if (!current_user_can('manage_options')) {
                $filters['user_id'] = get_current_user_id();
            }
            if (!empty($in['mine']) && $connection && $connection->grant_id > 0) {
                $filters['grant_id'] = $connection->grant_id;
            }
            $result = Logger::query($filters);
            $result['items'] = array_map(static function (array $row): array {
                unset($row['ip'], $row['grant_id']);
                $user = get_userdata((int) $row['user_id']);
                $row['user'] = $user ? $user->display_name : '';
                return $row;
            }, $result['items']);
            return $result;
        },
    ],

    'change-revert' => [
        'label' => 'Undo a change',
        'description' => 'Undoes a change recorded in the activity log: pass change_id (one object) or log_id (everything one call changed). Refused when the object changed again since, unless force is true.',
        'scope' => 'content:write',
        'capability' => 'edit_posts',
        'input' => [
            'change_id' => ['type' => 'integer', 'minimum' => 1],
            'log_id' => ['type' => 'integer', 'minimum' => 1],
            'force' => ['type' => 'boolean', 'default' => false],
        ],
        'execute' => static function (array $in): array|WP_Error {
            if (!empty($in['change_id'])) {
                return Revert::change((int) $in['change_id'], (bool) $in['force']);
            }
            if (!empty($in['log_id'])) {
                return Revert::log((int) $in['log_id'], (bool) $in['force']);
            }
            return new WP_Error('missing', 'Pass change_id or log_id.', ['status' => 400]);
        },
    ],
];

<?php

/**
 * Blocks: read a page as an outline of blocks, change one block, know which blocks and
 * patterns the site has.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Content\BlockPath;
use Concierge\Content\Posts;

$can_post = static fn (string $cap, mixed $id, string $general): bool => empty($id) || !get_post((int) $id)
    ? current_user_can($general)
    : current_user_can($cap, (int) $id);

return [
    'blocks-get' => [
        'label' => 'Read blocks',
        'description' => 'The blocks of an item as an outline: each with its path ("0", "2.1"), type, attributes and a short text preview. Use the paths with blocks_edit. Set path to read one branch; html: true adds each block\'s HTML.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => static fn (array $in): bool => $can_post('read_post', $in['id'] ?? null, 'read'),
        'input' => [
            'id' => Schema::id(),
            'path' => ['type' => 'string', 'description' => 'Only this block and its children.'],
            'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 6],
            'html' => ['type' => 'boolean', 'default' => false],
        ],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'read_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $blocks = parse_blocks($post->post_content);
            if (!empty($in['path'])) {
                $block = BlockPath::get($blocks, (string) $in['path']);
                if ($block === null) {
                    return new WP_Error('not_found', 'No block at that path.', ['status' => 404]);
                }
                $outline = BlockPath::outline([$block], (int) $in['depth'], '', (bool) $in['html']);
                $outline[0]['path'] = $in['path'];
                return ['id' => $post->ID, 'blocks' => $outline];
            }
            $out = ['id' => $post->ID, 'blocks' => BlockPath::outline($blocks, (int) $in['depth'], '', (bool) $in['html'])];
            if (Posts::builder($post) === 'elementor') {
                $out['note'] = 'This page is built with Elementor; use the elementor_* tools to edit what visitors see.';
            }
            return $out;
        },
    ],

    'blocks-edit' => [
        'label' => 'Edit blocks',
        'description' => 'Changes blocks in place, by path (from blocks_get), in one save. Operations run in order: insert (content as Markdown or block markup; position before, after, inside_start, inside_end; path "start"/"end" for the page), replace (a block with new content), remove, update_attrs (merge attributes: heading level, list ordered and text alignment also update the HTML; other attributes that show in the HTML need replace; null removes one), replace_text (find/replace inside one block\'s HTML), move (path to another place: to + position).',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => $can_post('edit_post', $in['id'] ?? null, 'edit_posts'),
        'input' => [
            'id' => Schema::id(),
            'operations' => [
                'type' => 'array',
                'minItems' => 1,
                'maxItems' => 50,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'op' => ['type' => 'string', 'enum' => ['insert', 'replace', 'remove', 'update_attrs', 'replace_text', 'move']],
                        'path' => ['type' => 'string'],
                        'position' => ['type' => 'string', 'enum' => ['before', 'after', 'inside_start', 'inside_end']],
                        'content' => ['type' => 'string'],
                        'format' => ['type' => 'string', 'enum' => ['auto', 'markdown', 'html', 'blocks']],
                        'attrs' => ['type' => 'object'],
                        'find' => ['type' => 'string'],
                        'replace' => ['type' => 'string'],
                        'to' => ['type' => 'string'],
                    ],
                    'required' => ['op', 'path'],
                ],
            ],
        ],
        'required' => ['id', 'operations'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            $blocks = BlockPath::apply(parse_blocks($post->post_content), (array) $in['operations'], $post->post_type);
            if (is_wp_error($blocks)) {
                return $blocks;
            }
            $saved = Posts::save(['content' => BlockPath::serialize($blocks), 'format' => 'blocks'], $post);
            if (is_wp_error($saved)) {
                return $saved;
            }
            $target = isset($saved['proposal_of']) ? get_post((int) $saved['id']) : get_post($post->ID);
            return [
                'id' => $post->ID,
                'saved_to' => (int) $saved['id'],
                'notices' => $saved['notices'] ?? [],
                'blocks' => BlockPath::outline(parse_blocks((string) $target?->post_content), 2),
            ];
        },
    ],

    'blocks-types' => [
        'label' => 'Block types',
        'description' => 'The blocks this site can use (core and from plugins), with what they are for. Set name to get one block\'s attributes and supports.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => [
            'search' => ['type' => 'string'],
            'name' => ['type' => 'string', 'description' => 'One block type, e.g. core/cover, with its attributes.'],
        ],
        'execute' => static function (array $in): array|WP_Error {
            $registry = WP_Block_Type_Registry::get_instance();
            if (!empty($in['name'])) {
                $type = $registry->get_registered((string) $in['name']);
                if (!$type) {
                    return new WP_Error('not_found', 'No such block type.', ['status' => 404]);
                }
                return array_filter([
                    'name' => $type->name,
                    'title' => $type->title,
                    'description' => $type->description,
                    'category' => $type->category,
                    'attributes' => $type->attributes,
                    'supports' => $type->supports,
                    'parent' => $type->parent,
                    'ancestor' => $type->ancestor,
                    'allowed_blocks' => $type->allowed_blocks ?? null,
                    'dynamic' => $type->is_dynamic(),
                ], static fn ($v) => $v !== null && $v !== []);
            }
            $search = mb_strtolower((string) ($in['search'] ?? ''));
            $out = [];
            foreach ($registry->get_all_registered() as $type) {
                if (!empty($type->parent) || (isset($type->supports['inserter']) && $type->supports['inserter'] === false)) {
                    continue;
                }
                $hay = mb_strtolower($type->name . ' ' . $type->title . ' ' . $type->description);
                if ($search !== '' && !str_contains($hay, $search)) {
                    continue;
                }
                $out[] = ['name' => $type->name, 'title' => $type->title, 'category' => $type->category];
            }
            return ['types' => $out, 'count' => count($out)];
        },
    ],

    'patterns-list' => [
        'label' => 'Block patterns',
        'description' => 'Ready-made layouts registered by the theme and plugins, and the site\'s own synced patterns. Insert one with pattern_insert.',
        'readonly' => true,
        'scope' => 'content:read',
        'capability' => 'edit_posts',
        'input' => ['search' => ['type' => 'string'], 'category' => ['type' => 'string']],
        'execute' => static function (array $in): array {
            $search = mb_strtolower((string) ($in['search'] ?? ''));
            $out = [];
            foreach (WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern) {
                if (!empty($in['category']) && !in_array($in['category'], (array) ($pattern['categories'] ?? []), true)) {
                    continue;
                }
                $hay = mb_strtolower($pattern['name'] . ' ' . $pattern['title'] . ' ' . ($pattern['description'] ?? ''));
                if ($search !== '' && !str_contains($hay, $search)) {
                    continue;
                }
                $out[] = array_filter(['name' => $pattern['name'], 'title' => $pattern['title'], 'categories' => $pattern['categories'] ?? [], 'description' => $pattern['description'] ?? '']);
            }
            foreach (get_posts(['post_type' => 'wp_block', 'posts_per_page' => 100, 'post_status' => 'publish']) as $synced) {
                if ($search !== '' && !str_contains(mb_strtolower($synced->post_title), $search)) {
                    continue;
                }
                $out[] = ['name' => 'synced/' . $synced->ID, 'title' => $synced->post_title, 'synced' => true];
            }
            return ['patterns' => $out];
        },
    ],

    'pattern-insert' => [
        'label' => 'Insert a pattern',
        'description' => 'Adds a block pattern (from patterns_list) to an item, at the end or next to a block path. Synced patterns are inserted as a reference that stays in sync.',
        'scope' => 'content:write',
        'capability' => static fn (array $in): bool => $can_post('edit_post', $in['id'] ?? null, 'edit_posts'),
        'input' => [
            'id' => Schema::id(),
            'pattern' => ['type' => 'string'],
            'path' => ['type' => 'string', 'default' => 'end', 'description' => 'Where: "end", "start", or a block path.'],
            'position' => ['type' => 'string', 'enum' => ['before', 'after', 'inside_start', 'inside_end'], 'default' => 'after'],
        ],
        'required' => ['id', 'pattern'],
        'execute' => static function (array $in): array|WP_Error {
            $post = Posts::find((int) $in['id'], 'edit_post');
            if (is_wp_error($post)) {
                return $post;
            }
            if (preg_match('#^synced/(\d+)$#', (string) $in['pattern'], $m)) {
                $content = '<!-- wp:block {"ref":' . (int) $m[1] . '} /-->';
            } else {
                $pattern = WP_Block_Patterns_Registry::get_instance()->get_registered((string) $in['pattern']);
                if (!$pattern) {
                    return new WP_Error('not_found', 'No such pattern. See patterns_list.', ['status' => 404]);
                }
                $content = (string) $pattern['content'];
            }
            $blocks = BlockPath::apply(parse_blocks($post->post_content), [[
                'op' => 'insert', 'path' => (string) $in['path'], 'position' => (string) $in['position'], 'content' => $content, 'format' => 'blocks',
            ]], $post->post_type);
            if (is_wp_error($blocks)) {
                return $blocks;
            }
            $saved = Posts::save(['content' => BlockPath::serialize($blocks), 'format' => 'blocks'], $post);
            return is_wp_error($saved) ? $saved : ['id' => $post->ID, 'inserted' => $in['pattern'], 'blocks' => BlockPath::outline(parse_blocks((string) get_post((int) $saved['id'])?->post_content), 1)];
        },
    ],
];

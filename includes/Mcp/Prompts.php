<?php

/**
 * Prompts: ready-made tasks a person picks in the client (slash commands in Claude).
 * Each one is a short brief that points the AI at the right tools and the site's rules.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

final class Prompts
{
    /** @return array<string,array{title:string,description:string,arguments:list<array{name:string,description:string,required:bool}>,text:string}> */
    public static function all(): array
    {
        $prompts = [
            'write-post' => [
                'title' => 'Write a blog post',
                'description' => 'Drafts a post on a topic, in the site\'s voice, with categories, tags and a featured image.',
                'arguments' => [
                    ['name' => 'topic', 'description' => 'What the post is about.', 'required' => true],
                    ['name' => 'audience', 'description' => 'Who it is for.', 'required' => false],
                    ['name' => 'length', 'description' => 'Roughly how long (e.g. 800 words).', 'required' => false],
                ],
                'text' => "Write a blog post for this WordPress site about: {topic}.\nAudience: {audience}. Length: {length}.\n\n1. Call site_info (sections: site, content, rules) and follow the site's rules and language.\n2. Look at two or three recent posts (content_list, content_get) to match the voice and structure.\n3. Write it in Markdown with a clear title, short paragraphs and H2 sections. Choose existing categories and tags where they fit.\n4. Save it with content_create as a draft, then give me the edit link and a two-line summary. Do not publish.",
            ],
            'seo-audit' => [
                'title' => 'SEO audit',
                'description' => 'Checks titles, descriptions, headings, images and links of a page or of the latest content, and proposes fixes.',
                'arguments' => [
                    ['name' => 'target', 'description' => 'A content id or URL; empty for the 10 latest items.', 'required' => false],
                ],
                'text' => "Audit the SEO of {target} on this site (if empty, the 10 most recent published items).\nUse seo_audit when it is available, otherwise content_get with include [\"seo\"]. Check: title and meta description (length, keyword), one H1, heading order, image alt text, internal links, slug.\nReport the problems as a table (item, issue, fix), most important first. Ask me before changing anything; then apply the fixes I approve.",
            ],
            'translate' => [
                'title' => 'Translate content',
                'description' => 'Creates the translation of a page or post in another language, linked to the original.',
                'arguments' => [
                    ['name' => 'id', 'description' => 'The content id.', 'required' => true],
                    ['name' => 'language', 'description' => 'The target language code (see site_info).', 'required' => true],
                ],
                'text' => "Translate content {id} into the language {language}.\nRead it with content_get (format markdown). Translate the title, the body, the excerpt and the SEO fields, keeping the formatting, block markup and links (point internal links to their {language} versions when translations_get finds them). Create it with translation_create as a draft linked to the original, and tell me what you could not translate.",
            ],
            'content-plan' => [
                'title' => 'Editorial calendar',
                'description' => 'Proposes a publishing plan from what the site already has and what is missing.',
                'arguments' => [
                    ['name' => 'weeks', 'description' => 'How many weeks to plan.', 'required' => false],
                    ['name' => 'goal', 'description' => 'What the content should achieve.', 'required' => false],
                ],
                'text' => "Plan {weeks} weeks of content for this site. Goal: {goal}.\nStudy the site (site_info, content_list of recent posts, categories with terms_list). Find gaps and topics worth updating. Propose a calendar table: week, title, angle, category, internal links. Do not create anything until I approve; then create the approved items as drafts with a short outline each.",
            ],
            'accessibility-review' => [
                'title' => 'Accessibility review',
                'description' => 'Reviews a page for headings, alt text, link text, contrast hints and structure.',
                'arguments' => [
                    ['name' => 'id', 'description' => 'The content id.', 'required' => true],
                ],
                'text' => "Review content {id} for accessibility. Read it with content_get (format blocks) and blocks_get.\nCheck: heading order, image alt text (media_get for images without alt), link text that makes sense out of context, lists used for lists, tables with headers, language of passages. List the issues with the block path and a fix; apply the fixes I approve with blocks_edit or media_update.",
            ],
        ];
        /** The prompts offered to MCP clients. */
        return apply_filters('concierge_prompts', $prompts);
    }

    /** @return array<string,mixed> */
    public static function list(Negotiated $negotiated): array
    {
        $out = [];
        foreach (self::all() as $name => $prompt) {
            $entry = ['name' => $name];
            if ($negotiated->since('2025-06-18')) {
                $entry['title'] = $prompt['title'];
            }
            $entry['description'] = $prompt['description'];
            $entry['arguments'] = $prompt['arguments'];
            $out[] = $entry;
        }
        return ['prompts' => $out];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function get(array $params, Negotiated $negotiated): array
    {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $prompts = self::all();
        if (!isset($prompts[$name])) {
            throw new RpcError(RpcError::INVALID_PARAMS, 'Unknown prompt: ' . $name, null, $negotiated->modern ? 400 : 200);
        }
        $prompt = $prompts[$name];
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        foreach ($prompt['arguments'] as $argument) {
            if ($argument['required'] && trim((string) ($args[$argument['name']] ?? '')) === '') {
                throw new RpcError(RpcError::INVALID_PARAMS, 'Missing required argument: ' . $argument['name'], null, $negotiated->modern ? 400 : 200);
            }
        }
        $text = (string) preg_replace_callback('/\{(\w+)\}/', static function ($m) use ($args) {
            $value = trim((string) ($args[$m[1]] ?? ''));
            return $value !== '' ? $value : '(not specified)';
        }, $prompt['text']);
        return [
            'description' => $prompt['description'],
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]],
        ];
    }
}

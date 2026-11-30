<?php

/**
 * The MCP revisions Concierge speaks, and what changes between them.
 *
 * Two eras on one endpoint: a request carrying `_meta["io.modelcontextprotocol/protocolVersion"]`
 * is 2026-07-28 (stateless, no handshake); anything else is the earlier, handshake-based
 * protocol, negotiated by `initialize` and then named by the MCP-Protocol-Version header.
 * Concierge never keeps a session, in either era.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

final class Protocol
{
    public const MODERN = ['2026-07-28'];
    public const LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    public const LATEST_LEGACY = '2025-11-25';
    /** What a legacy request without the header is assumed to be (2025-06-18 transport rule). */
    public const DEFAULT_LEGACY = '2025-03-26';

    public const META_VERSION = 'io.modelcontextprotocol/protocolVersion';
    public const META_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
    public const META_CLIENT = 'io.modelcontextprotocol/clientInfo';
    public const META_SERVER = 'io.modelcontextprotocol/serverInfo';

    /** @return list<string> */
    public static function supported(): array
    {
        return array_merge(self::MODERN, self::LEGACY);
    }

    public static function is_modern(string $version): bool
    {
        return in_array($version, self::MODERN, true);
    }

    /** True when $version is at least $since (versions are dates, so they compare as strings). */
    public static function since(string $version, string $since): bool
    {
        return strcmp($version, $since) >= 0;
    }

    /** @return array<string,mixed> */
    public static function server_info(): array
    {
        $info = [
            'name' => 'concierge',
            'title' => sprintf('Concierge — %s', wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)),
            'version' => CONCIERGE_VERSION,
            'description' => __('The WordPress site, its content and settings, as tools.', 'concierge'),
            'websiteUrl' => home_url('/'),
        ];
        $icon = get_site_icon_url(512);
        if ($icon) {
            $info['icons'] = [['src' => $icon, 'sizes' => ['512x512']]];
        }
        return $info;
    }

    /** @return array<string,mixed> */
    public static function capabilities(string $version): array
    {
        if (self::is_modern($version)) {
            return ['tools' => new \stdClass(), 'resources' => new \stdClass(), 'prompts' => new \stdClass()];
        }
        return [
            'tools' => ['listChanged' => false],
            'resources' => ['subscribe' => false, 'listChanged' => false],
            'prompts' => ['listChanged' => false],
        ];
    }
}

<?php

/**
 * Updates from GitHub Releases, through WordPress's own update screens.
 *
 * The plugin header's Update URI (github.com) makes WordPress ask the
 * update_plugins_github.com filter instead of WordPress.org. The answer comes from the
 * latest stable release of frascella-dev/concierge (pre-releases are skipped), cached for
 * twelve hours. This is the only call Concierge makes to a third party, and it sends nothing
 * about the site (a generic User-Agent, no URL).
 */

declare(strict_types=1);

namespace Concierge\Updater;

final class GitHub
{
    public const REPOSITORY = 'frascella-dev/concierge';
    private const CACHE = 'concierge_github_release';

    public static function boot(): void
    {
        add_filter('update_plugins_github.com', [self::class, 'check'], 10, 3);
        add_filter('plugins_api', [self::class, 'details'], 10, 3);
        add_action('upgrader_process_complete', static function (): void {
            delete_site_transient(self::CACHE);
        });
    }

    /**
     * The latest stable release, or null (no release, or GitHub unreachable).
     *
     * @return array{version:string,package:string,url:string,notes:string,published:string,requires:string,requires_php:string,tested:string}|null
     */
    public static function release(bool $fresh = false): ?array
    {
        $cached = $fresh ? false : get_site_transient(self::CACHE);
        if (is_array($cached)) {
            return $cached['release'] ?? null;
        }
        /** The GitHub repository updates come from ("owner/name"). */
        $repository = (string) apply_filters('concierge_update_repository', self::REPOSITORY);
        $response = wp_remote_get('https://api.github.com/repos/' . $repository . '/releases/latest', [
            'timeout' => 10,
            'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'Concierge-Updater'],
        ]);
        $release = null;
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if (is_array($data)) {
                $release = self::parse($data);
            }
        }
        // A failure is remembered for an hour, so a GitHub outage does not slow every admin page.
        set_site_transient(self::CACHE, ['release' => $release], $release ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
        return $release;
    }

    /**
     * @param array<string,mixed> $data GitHub's release object
     * @return array{version:string,package:string,url:string,notes:string,published:string,requires:string,requires_php:string,tested:string}|null
     */
    public static function parse(array $data): ?array
    {
        if (!empty($data['draft']) || !empty($data['prerelease'])) {
            return null;
        }
        $version = ltrim((string) ($data['tag_name'] ?? ''), 'vV');
        if (!preg_match('/^\d+\.\d+(\.\d+)?$/', $version)) {
            return null;
        }
        $package = '';
        foreach ((array) ($data['assets'] ?? []) as $asset) {
            if (($asset['name'] ?? '') === 'concierge-' . $version . '.zip' && str_starts_with((string) ($asset['browser_download_url'] ?? ''), 'https://github.com/')) {
                $package = (string) $asset['browser_download_url'];
            }
        }
        if ($package === '') {
            return null;
        }
        return [
            'version' => $version,
            'package' => $package,
            'url' => (string) ($data['html_url'] ?? 'https://github.com/' . self::REPOSITORY),
            'notes' => (string) ($data['body'] ?? ''),
            'published' => (string) ($data['published_at'] ?? ''),
            'requires' => '6.9',
            'requires_php' => '8.1',
            'tested' => '7.1',
        ];
    }

    /**
     * @param array<string,mixed>|false $update
     * @param array<string,mixed> $plugin_data
     * @return array<string,mixed>|false
     */
    public static function check(array|false $update, array $plugin_data, string $plugin_file): array|false
    {
        if ($plugin_file !== plugin_basename(CONCIERGE_FILE)) {
            return $update;
        }
        $release = self::release();
        if ($release === null) {
            return $update;
        }
        return [
            'id' => 'github.com/' . self::REPOSITORY,
            'slug' => 'concierge',
            'plugin' => $plugin_file,
            'version' => $release['version'],
            'new_version' => $release['version'],
            'url' => $release['url'],
            'package' => version_compare($release['version'], (string) ($plugin_data['Version'] ?? '0'), '>') ? $release['package'] : '',
            'requires' => $release['requires'],
            'requires_php' => $release['requires_php'],
            'tested' => $release['tested'],
            'icons' => self::icons(),
        ];
    }

    /**
     * The icon for the Updates and Plugins screens, served by the site itself (no third party).
     *
     * @return array<string,string>
     */
    public static function icons(): array
    {
        return [
            '1x' => CONCIERGE_URL . 'assets/icon-128x128.png',
            '2x' => CONCIERGE_URL . 'assets/icon-256x256.png',
            'svg' => CONCIERGE_URL . 'assets/icon.svg',
        ];
    }

    /** The "View details" window of the plugins screen. */
    public static function details(mixed $result, string $action, object $args): mixed
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'concierge') {
            return $result;
        }
        $release = self::release();
        if ($release === null) {
            return $result;
        }
        return (object) [
            'name' => 'Concierge',
            'slug' => 'concierge',
            'version' => $release['version'],
            'author' => '<a href="https://github.com/frascella-dev">Emanuele Frascella</a>',
            'homepage' => 'https://github.com/' . self::REPOSITORY,
            'requires' => $release['requires'],
            'requires_php' => $release['requires_php'],
            'tested' => $release['tested'],
            'last_updated' => $release['published'],
            'download_link' => $release['package'],
            'icons' => self::icons(),
            'sections' => [
                'description' => esc_html__('The MCP server for WordPress: connect Claude and ChatGPT to your site, within the rules you set, with every change logged and reversible.', 'concierge'),
                'changelog' => wp_kses_post(\Concierge\Content\Markdown::to_html($release['notes'])),
            ],
        ];
    }
}

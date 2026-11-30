<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Updater\GitHub;

final class UpdaterTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $release = [];
    private int $requests = 0;

    public function set_up(): void
    {
        parent::set_up();
        delete_site_transient('concierge_github_release');
        $this->release = [
            'tag_name' => 'v9.1.0',
            'draft' => false,
            'prerelease' => false,
            'html_url' => 'https://github.com/frascella-dev/concierge/releases/tag/v9.1.0',
            'body' => "- **New** things",
            'published_at' => '2026-12-01T00:00:00Z',
            'assets' => [['name' => 'concierge-9.1.0.zip', 'browser_download_url' => 'https://github.com/frascella-dev/concierge/releases/download/v9.1.0/concierge-9.1.0.zip']],
        ];
        add_filter('pre_http_request', function ($pre, $args, $url) {
            if (!str_starts_with($url, 'https://api.github.com/')) {
                return $pre;
            }
            $this->requests++;
            $this->assertSame('Concierge-Updater', $args['headers']['User-Agent']);
            return ['response' => ['code' => 200, 'message' => 'OK'], 'headers' => [], 'body' => (string) wp_json_encode($this->release), 'cookies' => []];
        }, 10, 3);
    }

    public function test_offers_a_newer_stable_release_and_caches_it(): void
    {
        $file = plugin_basename(CONCIERGE_FILE);
        $update = GitHub::check(false, ['Version' => '1.0.0'], $file);
        $this->assertSame('9.1.0', $update['new_version']);
        $this->assertStringEndsWith('concierge-9.1.0.zip', $update['package']);
        $this->assertStringStartsWith(CONCIERGE_URL, $update['icons']['2x'], 'the icon comes from the site, not GitHub');
        foreach ($update['icons'] as $url) {
            $this->assertFileExists(CONCIERGE_DIR . substr($url, strlen(CONCIERGE_URL)));
        }
        GitHub::check(false, ['Version' => '1.0.0'], $file);
        $this->assertSame(1, $this->requests, 'cached');
        $this->assertSame('', GitHub::check(false, ['Version' => '9.1.0'], $file)['package'], 'nothing to download when current');
        $this->assertFalse(GitHub::check(false, ['Version' => '1.0.0'], 'other/other.php'));
    }

    public function test_pre_releases_and_releases_without_the_zip_are_ignored(): void
    {
        $this->assertNull(GitHub::parse(['prerelease' => true] + $this->release));
        $this->assertNull(GitHub::parse(['assets' => []] + $this->release));
        $this->assertNull(GitHub::parse(['assets' => [['name' => 'concierge-9.1.0.zip', 'browser_download_url' => 'https://evil.example/x.zip']]] + $this->release));
    }

    public function test_details_window(): void
    {
        $info = GitHub::details(false, 'plugin_information', (object) ['slug' => 'concierge']);
        $this->assertSame('9.1.0', $info->version);
        $this->assertStringContainsString('<strong>New</strong>', $info->sections['changelog']);
        $this->assertFalse(GitHub::details(false, 'plugin_information', (object) ['slug' => 'akismet']));
    }
}

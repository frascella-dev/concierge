<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Settings;

final class AdminTest extends TestCase
{
    /**
     * @param array<string,mixed> $body
     */
    private function admin_request(string $method, string $path, array $body = [], int $user = 0): \WP_REST_Response
    {
        wp_set_current_user($user ?: self::$admin);
        $request = new \WP_REST_Request($method, '/concierge/v1/admin' . $path);
        if ($body !== []) {
            if ($method === 'GET') {
                $request->set_query_params($body);
            } else {
                $request->set_header('Content-Type', 'application/json');
                $request->set_body((string) wp_json_encode($body));
            }
        }
        return rest_do_request($request);
    }

    public function test_only_administrators_reach_the_admin_api(): void
    {
        $this->assertSame(403, $this->admin_request('GET', '/state', [], self::$editor)->get_status());
        $state = $this->admin_request('GET', '/state')->get_data();
        $this->assertSame(CONCIERGE_VERSION, $state['version']);
        $this->assertStringEndsWith('/concierge/v1/mcp', $state['endpoint']);
    }

    public function test_settings_are_sanitized_and_clamped(): void
    {
        $data = $this->admin_request('POST', '/settings', [
            'access_ttl' => 5,
            'bulk_limit' => 100000,
            'exposure' => 'nonsense',
            'brief' => "Plain <script>x</script>tone",
            'unknown_key' => 'ignored',
        ])->get_data();
        $this->assertSame(300, $data['settings']['access_ttl']);
        $this->assertSame(500, $data['settings']['bulk_limit']);
        $this->assertSame('direct', $data['settings']['exposure']);
        $this->assertStringNotContainsString('<script>', $data['settings']['brief']);
        $this->assertArrayNotHasKey('unknown_key', Settings::all());
        $this->assertStringContainsString('Plain', $data['instructions']);
    }

    public function test_tool_catalog_reflects_toggles(): void
    {
        Settings::update(['disabled_tools' => ['content-delete']]);
        $tools = array_column($this->admin_request('GET', '/tools')->get_data()['tools'], null, 'name');
        $this->assertFalse($tools['content_delete']['enabled']);
        $this->assertTrue($tools['content_list']['enabled']);
    }

    public function test_runner_logs_and_revert_undoes(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Before']);
        $run = $this->admin_request('POST', '/tools/run', ['tool' => 'content_update', 'input' => ['id' => $post, 'title' => 'After']])->get_data();
        $this->assertTrue($run['ok']);
        $this->assertSame('After', get_the_title($post));
        $this->assertNotEmpty($run['changes']);

        $log = $this->admin_request('GET', '/activity', ['tool' => 'content_update'])->get_data();
        $this->assertSame($run['log_id'], $log['items'][0]['id']);
        $this->assertSame('admin', $log['items'][0]['channel']);

        $this->assertSame(200, $this->admin_request('POST', '/activity/revert', ['log_id' => $run['log_id']])->get_status());
        $this->assertSame('Before', get_the_title($post));
    }

    public function test_revert_refuses_when_changed_since_unless_forced(): void
    {
        $post = self::factory()->post->create(['post_title' => 'One']);
        $run = $this->admin_request('POST', '/tools/run', ['tool' => 'content_update', 'input' => ['id' => $post, 'title' => 'Two']])->get_data();
        wp_update_post(['ID' => $post, 'post_title' => 'Three']);

        $refused = $this->admin_request('POST', '/activity/revert', ['change_id' => $run['changes'][0]]);
        $this->assertSame('changed_since', $refused->as_error()->get_error_code());
        $this->assertSame('Three', get_the_title($post));

        $this->assertSame(200, $this->admin_request('POST', '/activity/revert', ['change_id' => $run['changes'][0], 'force' => true])->get_status());
        $this->assertSame('One', get_the_title($post));
    }

    public function test_proposals_list_apply_and_discard(): void
    {
        Settings::update(['draft_only' => true]);
        $live = self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Live', 'post_content' => 'Old text']);
        $proposal = $this->ok('content_update', ['id' => $live, 'content' => 'New text']);

        $list = $this->admin_request('GET', '/proposals')->get_data()['proposals'];
        $this->assertSame([$proposal['id']], array_column($list, 'id'));
        $this->assertSame($live, $list[0]['original']);
        $this->assertStringContainsString('New text', $list[0]['diff']);

        $this->assertSame(200, $this->admin_request('POST', '/proposals/' . $proposal['id'] . '/apply')->get_status());
        $this->assertStringContainsString('New text', get_post($live)->post_content);

        $second = $this->ok('content_update', ['id' => $live, 'content' => 'Unwanted']);
        $this->assertSame(200, $this->admin_request('DELETE', '/proposals/' . $second['id'])->get_status());
        $this->assertNull(get_post($second['id']));
        $this->assertStringNotContainsString('Unwanted', get_post($live)->post_content);
    }

    public function test_connections_revoke_all(): void
    {
        \Concierge\Admin\Profile::create_token(self::$admin, 'Script', 'read', 'never');
        $this->assertNotEmpty($this->admin_request('GET', '/connections')->get_data()['connections']);
        $this->admin_request('POST', '/connections/revoke-all');
        $this->assertSame([], $this->admin_request('GET', '/connections')->get_data()['connections']);
    }

    public function test_site_health_registers_the_async_test(): void
    {
        $tests = apply_filters('site_status_tests', ['direct' => [], 'async' => []]);
        $this->assertArrayHasKey('concierge', $tests['async']);
    }
}

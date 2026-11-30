<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Settings;

final class ProtocolTest extends TestCase
{
    public function test_initialize_echoes_a_supported_version(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']]]);
        $this->assertSame(200, $status);
        $this->assertSame('2025-06-18', $response['result']['protocolVersion']);
        $this->assertSame('concierge', $response['result']['serverInfo']['name']);
        $this->assertNotEmpty($response['result']['instructions']);
    }

    public function test_initialize_offers_latest_legacy_for_unknown_version(): void
    {
        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2099-01-01', 'capabilities' => []]]);
        $this->assertSame('2025-11-25', $response['result']['protocolVersion']);
    }

    public function test_notification_is_accepted_without_body(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['mcp-protocol-version' => '2025-06-18']);
        $this->assertNull($response);
        $this->assertSame(202, $status);
    }

    public function test_modern_discover(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 'd', 'method' => 'server/discover', 'params' => ['_meta' => $this->modern_meta()]], $this->modern_headers('server/discover'));
        $this->assertSame(200, $status);
        $result = $response['result'];
        $this->assertSame('complete', $result['resultType']);
        $this->assertContains('2026-07-28', $result['supportedVersions']);
        $this->assertContains('2025-11-25', $result['supportedVersions']);
        $this->assertSame('public', $result['cacheScope']);
        $this->assertIsInt($result['ttlMs']);
        $this->assertSame('concierge', $result['_meta']['io.modelcontextprotocol/serverInfo']['name']);
    }

    public function test_modern_requires_client_capabilities(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]], $this->modern_headers('tools/list'));
        $this->assertSame(400, $status);
        $this->assertSame(-32602, $response['error']['code']);
    }

    public function test_modern_header_mismatch(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'site_info', '_meta' => $this->modern_meta()]], $this->modern_headers('tools/call', 'content_list'));
        $this->assertSame(400, $status);
        $this->assertSame(-32020, $response['error']['code']);
    }

    public function test_modern_header_base64_value(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'site_info', 'arguments' => ['sections' => ['site']], '_meta' => $this->modern_meta()]], $this->modern_headers('tools/call', '=?base64?' . base64_encode('site_info') . '?='));
        $this->assertSame(200, $status, wp_json_encode($response));
        $this->assertFalse($response['result']['isError']);
    }

    public function test_unsupported_version(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '1900-01-01', 'io.modelcontextprotocol/clientCapabilities' => []]]]);
        $this->assertSame(400, $status);
        $this->assertSame(-32022, $response['error']['code']);
        $this->assertSame('1900-01-01', $response['error']['data']['requested']);
        $this->assertContains('2026-07-28', $response['error']['data']['supported']);
    }

    public function test_legacy_header_with_unknown_version(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['mcp-protocol-version' => '2020-01-01']);
        $this->assertSame(400, $status);
        $this->assertSame(-32022, $response['error']['code']);
    }

    public function test_unknown_method(): void
    {
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'nope/nope', 'params' => ['_meta' => $this->modern_meta()]], $this->modern_headers('nope/nope'));
        $this->assertSame(404, $status);
        $this->assertSame(-32601, $response['error']['code']);
        [$response, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'nope/nope'], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertSame(200, $status);
        $this->assertSame(-32601, $response['error']['code']);
    }

    public function test_batch_only_for_2025_03_26(): void
    {
        $batch = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ];
        [$response, $status] = $this->rpc($batch, ['mcp-protocol-version' => '2025-03-26']);
        $this->assertSame(200, $status);
        $this->assertCount(2, $response);
        [, $status] = $this->rpc($batch, ['mcp-protocol-version' => '2025-06-18']);
        $this->assertSame(400, $status);
    }

    public function test_tools_list_shape_per_version(): void
    {
        [$old] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['mcp-protocol-version' => '2024-11-05']);
        $tool = $old['result']['tools'][0];
        $this->assertArrayNotHasKey('annotations', $tool);
        $this->assertArrayNotHasKey('title', $tool);

        [$new] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['mcp-protocol-version' => '2025-11-25']);
        $byName = array_column($new['result']['tools'], null, 'name');
        $this->assertArrayHasKey('content_list', $byName);
        $this->assertTrue($byName['content_list']['annotations']['readOnlyHint']);
        $this->assertFalse($byName['content_list']['annotations']['destructiveHint']);
        $this->assertTrue($byName['content_delete']['annotations']['destructiveHint']);
        $this->assertArrayHasKey('openWorldHint', $byName['content_create']['annotations']);
        $this->assertSame('Search the site', $byName['search']['title']);
        $this->assertArrayHasKey('outputSchema', $byName['search']);
        // Empty property maps are objects on the wire.
        $this->assertSame('{}', wp_json_encode($byName['site_health']['inputSchema']['properties']));

        [$modern] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $this->modern_meta()]], $this->modern_headers('tools/list'));
        $this->assertSame('complete', $modern['result']['resultType']);
        $this->assertSame('private', $modern['result']['cacheScope']);
    }

    public function test_tools_list_follows_scopes(): void
    {
        $connection = $this->connection(0, ['content:read']);
        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['mcp-protocol-version' => '2025-11-25'], $connection);
        $names = array_column($response['result']['tools'], 'name');
        $this->assertContains('content_get', $names);
        $this->assertNotContains('content_create', $names);
        $this->assertNotContains('site_health', $names);
    }

    public function test_tools_call_result_and_structured_content(): void
    {
        self::factory()->post->create(['post_title' => 'Hello there']);
        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'content_list', 'arguments' => ['search' => 'Hello there']]], ['mcp-protocol-version' => '2025-06-18']);
        $result = $response['result'];
        $this->assertFalse($result['isError']);
        $this->assertSame('Hello there', $result['structuredContent']['items'][0]['title']);
        $this->assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true));

        [$old] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'content_list', 'arguments' => []]], ['mcp-protocol-version' => '2025-03-26']);
        $this->assertArrayNotHasKey('structuredContent', $old['result']);
    }

    public function test_tools_call_errors(): void
    {
        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'does_not_exist']], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertSame(-32602, $response['error']['code']);

        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'content_get', 'arguments' => ['id' => 'abc']]], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertTrue($response['result']['isError']);
        $this->assertStringContainsString('id', $response['result']['content'][0]['text']);

        $connection = $this->connection(0, ['content:read']);
        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'content_create', 'arguments' => ['title' => 'x']]], ['mcp-protocol-version' => '2025-11-25'], $connection);
        $this->assertTrue($response['result']['isError']);
        $this->assertStringContainsString('content:write', $response['result']['content'][0]['text']);
    }

    public function test_changes_are_reported_to_the_client(): void
    {
        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'content_create', 'arguments' => ['title' => 'Tracked']]], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertFalse($response['result']['isError']);
        $this->assertStringContainsString('change_revert', $response['result']['content'][1]['text']);
        $this->assertNotEmpty($response['result']['_meta']['concierge/changes']);
    }

    public function test_destructive_tool_asks_for_confirmation_when_client_can(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Doomed', 'post_status' => 'draft']);
        $caps = ['elicitation' => []];
        $params = ['name' => 'content_delete', 'arguments' => ['id' => $post], '_meta' => $this->modern_meta($caps)];
        $headers = $this->modern_headers('tools/call', 'content_delete');
        $connection = $this->connection(0, null, 'mcp', $caps);

        [$first] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params], $headers, $connection);
        $this->assertSame('input_required', $first['result']['resultType']);
        $this->assertSame('elicitation/create', $first['result']['inputRequests']['confirm']['method']);
        $this->assertSame('draft', get_post_status($post));

        // A tampered state is not accepted: the question is asked again.
        $tampered = $params + ['requestState' => 'x.y', 'inputResponses' => ['confirm' => ['action' => 'accept', 'content' => ['confirm' => true]]]];
        [$again] = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => $tampered], $headers, $connection);
        $this->assertSame('input_required', $again['result']['resultType']);

        $retry = $params + ['requestState' => $first['result']['requestState'], 'inputResponses' => ['confirm' => ['action' => 'accept', 'content' => ['confirm' => true]]]];
        [$done] = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => $retry], $headers, $connection);
        $this->assertSame('complete', $done['result']['resultType']);
        $this->assertFalse($done['result']['isError']);
        $this->assertSame('trash', get_post_status($post));
    }

    public function test_gateway_mode(): void
    {
        Settings::update(['exposure' => 'gateway']);
        [$list] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertSame(['find_tools', 'describe_tool', 'run_tool'], array_column($list['result']['tools'], 'name'));

        [$found] = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'find_tools', 'arguments' => ['query' => 'revisions']]], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertContains('content_revisions', array_column($found['result']['structuredContent']['tools'], 'name'));

        [$ran] = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'run_tool', 'arguments' => ['name' => 'site_info', 'arguments' => ['sections' => ['site']]]]], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertFalse($ran['result']['isError']);
        $this->assertArrayHasKey('site', $ran['result']['structuredContent']);
    }

    public function test_resources_and_prompts(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Readable', 'post_content' => '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->']);
        [$read] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'concierge://content/' . $post]], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertStringContainsString('# Readable', $read['result']['contents'][0]['text']);

        [$missing] = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => 'concierge://content/999999']], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertSame(-32002, $missing['error']['code']);

        [$prompts] = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'prompts/list'], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertContains('write-post', array_column($prompts['result']['prompts'], 'name'));

        [$prompt] = $this->rpc(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'prompts/get', 'params' => ['name' => 'write-post', 'arguments' => ['topic' => 'Gardens']]], ['mcp-protocol-version' => '2025-11-25']);
        $this->assertStringContainsString('Gardens', $prompt['result']['messages'][0]['content']['text']);
    }

    public function test_kill_switch_stops_everything_but_the_handshake(): void
    {
        $post = self::factory()->post->create(['post_status' => 'private', 'post_title' => 'Secret plans']);
        \Concierge\Settings::update(['enabled' => false]);
        $legacy = ['mcp-protocol-version' => '2025-06-18'];
        foreach ([
            ['method' => 'tools/list'],
            ['method' => 'resources/list'],
            ['method' => 'resources/read', 'params' => ['uri' => 'concierge://content/' . $post]],
            ['method' => 'prompts/list'],
        ] as $call) {
            [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1] + $call, $legacy);
            $this->assertSame(-32000, $response['error']['code'] ?? null, $call['method']);
        }
        [$ping] = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'], $legacy);
        $this->assertArrayHasKey('result', $ping);
        [$discover, $status] = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => ['_meta' => $this->modern_meta()]], $this->modern_headers('tools/list'));
        $this->assertSame(503, $status);
    }

    public function test_resource_reads_follow_the_content_rules(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'A page']);
        \Concierge\Settings::update(['post_types' => ['post']]);
        [$response] = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'concierge://content/' . $page]], ['mcp-protocol-version' => '2025-06-18']);
        $this->assertArrayHasKey('error', $response);
    }
}

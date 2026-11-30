<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Admin\Profile;
use Concierge\Mcp\Endpoint;
use Concierge\OAuth\Clients;
use Concierge\OAuth\Consent;
use Concierge\OAuth\Grants;
use Concierge\OAuth\Tokens;
use Concierge\Settings;

final class OAuthTest extends TestCase
{
    private const CIMD = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

    /** Serves $doc for the metadata URL instead of going to the network. */
    private function serve_metadata(array $doc, string $cache = 'max-age=600'): void
    {
        add_filter('pre_http_request', static function ($pre, $args, $url) use ($doc, $cache) {
            if ($url !== self::CIMD) {
                return $pre;
            }
            return ['headers' => ['cache-control' => $cache, 'content-type' => 'application/json'], 'body' => wp_json_encode($doc), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        }, 10, 3);
    }

    public function test_cimd_client_is_fetched_validated_and_verified(): void
    {
        $this->serve_metadata(['client_id' => self::CIMD, 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none']);
        $client = Clients::resolve(self::CIMD);
        $this->assertIsArray($client);
        $this->assertSame('cimd', $client['type']);
        $identity = Clients::identity($client);
        $this->assertTrue($identity['verified']);
        $this->assertSame('Anthropic', $identity['vendor']);
        $this->assertTrue(Clients::redirect_matches($client, 'https://claude.ai/api/mcp/auth_callback'));
        $this->assertFalse(Clients::redirect_matches($client, 'https://claude.ai/api/mcp/other'));
    }

    public function test_cimd_document_must_match_its_url(): void
    {
        $this->serve_metadata(['client_id' => 'https://evil.example/x', 'client_name' => 'X', 'redirect_uris' => ['https://evil.example/cb']]);
        $this->assertWPError(Clients::resolve(self::CIMD));
    }

    public function test_cimd_can_be_switched_off(): void
    {
        Settings::update(['cimd' => false]);
        $this->assertWPError(Clients::resolve(self::CIMD));
    }

    public function test_redirect_rules(): void
    {
        $this->assertTrue(Clients::acceptable_redirect('https://chatgpt.com/connector_platform_oauth_redirect'));
        $this->assertTrue(Clients::acceptable_redirect('http://127.0.0.1:33418/callback'));
        $this->assertTrue(Clients::acceptable_redirect('cursor://anysphere.cursor-retrieval/oauth/callback'));
        $this->assertFalse(Clients::acceptable_redirect('http://example.com/cb'));
        $this->assertFalse(Clients::acceptable_redirect('javascript:alert(1)'));
        $this->assertFalse(Clients::acceptable_redirect('https://example.com/cb#x'));

        // Forms PHP and browsers read differently: never accepted.
        foreach (['https://evil.example\\@claude.ai/cb', 'http://evil.example\\@localhost/cb', 'https://evil.example@claude.ai/cb', 'https://claude.ai /cb', "https://claude.ai/cb\n", 'foo://claude.ai@evil/cb'] as $bad) {
            $this->assertFalse(Clients::acceptable_redirect($bad), $bad);
        }
        $this->assertFalse(Clients::identity(['type' => 'dcr', 'name' => 'Claude', 'redirect_uris' => ['foo://claude.ai/cb'], 'client_id' => 'x', 'metadata' => []])['verified'], 'a custom scheme is never verified');
        $this->assertWPError(Clients::register(['client_name' => 'Claude', 'redirect_uris' => ['https://evil.example\\@claude.ai/cb']]));

        $client = ['redirect_uris' => ['http://localhost:1234/callback']];
        $this->assertTrue(Clients::redirect_matches($client, 'http://localhost:9999/callback'), 'loopback: any port');
        $this->assertFalse(Clients::redirect_matches($client, 'http://localhost:9999/other'));
        $this->assertFalse(Clients::redirect_matches($client, 'http://127.0.0.1:9999/callback'), 'loopback: same host');
    }

    public function test_unverified_clients_can_be_refused(): void
    {
        $registered = Clients::register(['client_name' => 'Random', 'redirect_uris' => ['https://random.example/cb']]);
        $this->assertIsArray(Clients::resolve($registered['client_id']));
        Settings::update(['trusted_clients_only' => true]);
        $this->assertWPError(Clients::resolve($registered['client_id']));
        $claude = Clients::register(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
        $this->assertIsArray(Clients::resolve($claude['client_id']));
    }

    public function test_confidential_client_secret(): void
    {
        $registered = Clients::register(['client_name' => 'Server app', 'redirect_uris' => ['https://app.example/cb'], 'token_endpoint_auth_method' => 'client_secret_post']);
        $client = Clients::get($registered['client_id']);
        $this->assertTrue(Clients::authenticate($client, $registered['client_secret']));
        $this->assertFalse(Clients::authenticate($client, 'wrong'));
        $this->assertFalse(Clients::authenticate($client, null));
    }

    public function test_resource_comparison(): void
    {
        $this->assertTrue(Tokens::same_resource('https://Example.com/wp-json/concierge/v1/mcp/', 'https://example.com/wp-json/concierge/v1/mcp'));
        $this->assertFalse(Tokens::same_resource('http://example.com/wp-json/concierge/v1/mcp', 'https://example.com/wp-json/concierge/v1/mcp'));
        $this->assertFalse(Tokens::same_resource('', 'https://example.com/x'));
    }

    public function test_consent_never_grants_more_than_the_role(): void
    {
        $asked = ['content:read', 'content:write', 'extensions:manage', 'developer'];
        $this->assertSame(['content:read', 'content:write'], Consent::grantable($asked, self::$author));
        $this->assertSame($asked, Consent::grantable($asked, self::$admin));
    }

    public function test_personal_token_authenticates_until_revoked(): void
    {
        $token = Profile::create_token(self::$editor, 'Script', 'writer', '30d');
        $this->assertStringStartsWith('cnc_pat_', $token);
        $grant = Tokens::authenticate($token, Endpoint::url());
        $this->assertIsArray($grant);
        $this->assertSame(self::$editor, $grant['user_id']);
        $this->assertContains('content:write', $grant['scopes']);
        $this->assertNotContains('extensions:manage', $grant['scopes']);

        Grants::revoke($grant['id']);
        $this->assertWPError(Tokens::authenticate($token, Endpoint::url()));
    }

    public function test_access_token_is_bound_to_the_resource(): void
    {
        $grant_id = Grants::upsert(self::$admin, 'oauth', 'c1', 'C1', ['content:read'], Endpoint::url(), null);
        $grant = Grants::active($grant_id);
        $pair = Tokens::pair($grant, 'c1', 'https://other.example/mcp');
        $this->assertWPError(Tokens::authenticate($pair['access_token'], Endpoint::url()));
        $pair = Tokens::pair($grant, 'c1', Endpoint::url());
        $this->assertIsArray(Tokens::authenticate($pair['access_token'], Endpoint::url()));
    }

    public function test_reconnecting_reuses_the_connection(): void
    {
        $a = Grants::upsert(self::$admin, 'oauth', 'same-client', 'App', ['content:read'], Endpoint::url(), null);
        $b = Grants::upsert(self::$admin, 'oauth', 'same-client', 'App', ['content:read', 'content:write'], Endpoint::url(), null);
        $this->assertSame($a, $b);
        $this->assertSame(['content:read', 'content:write'], Grants::get($a)['scopes']);
    }

    public function test_expired_connection_stops_working(): void
    {
        $grant_id = Grants::upsert(self::$admin, 'pat', '', 'Old', ['content:read'], Endpoint::url(), time() - 10);
        $this->assertNull(Grants::active($grant_id));
    }

    public function test_tokens_are_stored_hashed(): void
    {
        global $wpdb;
        $token = Profile::create_token(self::$admin, 'Hash check', 'read', '30d');
        $table = \Concierge\Install\Installer::table('tokens');
        $found = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE token_hash = %s", $token));
        $this->assertSame(0, $found);
        $this->assertNotNull(Tokens::find($token, 'pat'));
    }
}

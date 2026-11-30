<?php

declare(strict_types=1);

namespace Concierge\Tests;

use Concierge\Abilities\Executor;
use Concierge\Abilities\Outcome;
use Concierge\Abilities\Registry;
use Concierge\Connection;
use Concierge\Mcp\Server;
use Concierge\Settings;

abstract class TestCase extends \WP_UnitTestCase
{
    protected static int $admin = 0;
    protected static int $editor = 0;
    protected static int $author = 0;
    protected static int $subscriber = 0;

    public static function wpSetUpBeforeClass(\WP_UnitTest_Factory $factory): void
    {
        self::$admin = $factory->user->create(['role' => 'administrator']);
        self::$editor = $factory->user->create(['role' => 'editor']);
        self::$author = $factory->user->create(['role' => 'author']);
        self::$subscriber = $factory->user->create(['role' => 'subscriber']);
    }

    public function set_up(): void
    {
        parent::set_up();
        delete_option(CONCIERGE_OPTION);
        Settings::flush();
        Settings::update(['rate_limit' => 0, 'roles' => ['administrator', 'editor', 'author']]);
        // Elementor (integration runs) expects its kit: without one it throws on option changes.
        if (class_exists('Elementor\\Core\\Kits\\Manager') && !get_post((int) get_option('elementor_active_kit'))) {
            delete_option('elementor_active_kit');
            \Elementor\Core\Kits\Manager::create_default_kit();
        }
        wp_set_current_user(self::$admin);
    }

    /** @param list<string>|null $scopes */
    protected function connection(int $user = 0, ?array $scopes = null, string $channel = 'mcp', array $client_caps = []): Connection
    {
        return new Connection($user ?: self::$admin, $channel, $scopes, 7, 'Test client', 'test', 'oauth', $client_caps);
    }

    /**
     * @param array<string,mixed> $input
     * @param list<string>|null   $scopes
     */
    protected function call(string $tool, array $input = [], int $user = 0, ?array $scopes = null): Outcome
    {
        $found = Registry::find_by_mcp_name($tool);
        $this->assertNotNull($found, "Tool {$tool} exists");
        return Executor::call($found, $input, $this->connection($user, $scopes));
    }

    /** @return array<string,mixed> the result of a call that must succeed */
    protected function ok(string $tool, array $input = [], int $user = 0, ?array $scopes = null): array
    {
        $outcome = $this->call($tool, $input, $user, $scopes);
        $this->assertTrue($outcome->ok(), $tool . ' failed: ' . ($outcome->error()?->get_error_message() ?? ''));
        return (array) $outcome->result;
    }

    protected function error_code(string $tool, array $input = [], int $user = 0, ?array $scopes = null): string
    {
        $outcome = $this->call($tool, $input, $user, $scopes);
        $this->assertFalse($outcome->ok(), $tool . ' should have failed');
        return (string) $outcome->error()?->get_error_code();
    }

    /**
     * @param array<string,mixed>   $message
     * @param array<string,string>  $headers
     * @return array{0:mixed,1:int}
     */
    protected function rpc(array $message, array $headers = [], ?Connection $connection = null): array
    {
        $server = new Server($connection ?? $this->connection(), 'http', $headers);
        return $server->handle($message);
    }

    /** @return array<string,mixed> the _meta a 2026-07-28 request carries */
    protected function modern_meta(array $capabilities = []): array
    {
        return [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            // As decoded from the wire: JSON objects are PHP arrays.
            'io.modelcontextprotocol/clientCapabilities' => $capabilities,
        ];
    }

    /** @return array<string,string> */
    protected function modern_headers(string $method, ?string $name = null): array
    {
        $headers = ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => $method];
        if ($name !== null) {
            $headers['mcp-name'] = $name;
        }
        return $headers;
    }
}

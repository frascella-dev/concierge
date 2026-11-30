<?php

/**
 * Who is calling and with which permissions: the WordPress user, the client, the scopes.
 *
 * A connection without scopes (null) is limited only by the user's capabilities: that is
 * WP-CLI, the admin's tool runner, and Application Passwords (which carry no scopes).
 */

declare(strict_types=1);

namespace Concierge;

use Concierge\Policy\Scopes;

final class Connection
{
    /** The connection of the call being executed, if any. */
    private static ?self $current = null;

    /**
     * @param list<string>|null        $scopes
     * @param array<string,mixed>|null $client_capabilities MCP capabilities the client declared.
     */
    public function __construct(
        public readonly int $user_id,
        public readonly string $channel = 'mcp',
        public readonly ?array $scopes = null,
        public readonly int $grant_id = 0,
        public readonly string $client = '',
        public readonly string $client_id = '',
        public readonly string $auth = 'none',
        public readonly ?array $client_capabilities = null,
        public readonly string $protocol = '',
    ) {
    }

    public function allows(string $scope): bool
    {
        return $this->scopes === null || Scopes::satisfies($this->scopes, $scope);
    }

    public function with_client(array $capabilities, string $protocol): self
    {
        return new self(
            $this->user_id,
            $this->channel,
            $this->scopes,
            $this->grant_id,
            $this->client,
            $this->client_id,
            $this->auth,
            $capabilities,
            $protocol,
        );
    }

    public function client_supports(string $capability): bool
    {
        return is_array($this->client_capabilities) && array_key_exists($capability, $this->client_capabilities);
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public static function set_current(?self $connection): void
    {
        self::$current = $connection;
    }

    /** The connection of the logged-in user, used by WP-CLI and the admin app. */
    public static function for_current_user(string $channel): self
    {
        return new self(get_current_user_id(), $channel, null, 0, $channel === 'cli' ? 'WP-CLI' : 'WordPress admin', '', $channel);
    }
}

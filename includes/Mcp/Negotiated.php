<?php

/**
 * The protocol revision one request speaks, and what its client declared.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

final class Negotiated
{
    /**
     * @param array<string,mixed> $client_capabilities
     * @param array<string,mixed> $client_info
     */
    public function __construct(
        public readonly string $version,
        public readonly bool $modern,
        public readonly array $client_capabilities = [],
        public readonly array $client_info = [],
    ) {
    }

    public function since(string $version): bool
    {
        return Protocol::since($this->version, $version);
    }
}

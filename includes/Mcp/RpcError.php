<?php

/**
 * A JSON-RPC error, with the HTTP status the Streamable HTTP transport answers it with.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

final class RpcError extends \RuntimeException
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;
    public const HEADER_MISMATCH = -32020;
    public const MISSING_CLIENT_CAPABILITY = -32021;
    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;

    public function __construct(
        int $code,
        string $message,
        public readonly mixed $data = null,
        public readonly int $http_status = 200,
    ) {
        parent::__construct($message, $code);
    }

    /** @return array<string,mixed> */
    public function to_array(): array
    {
        $error = ['code' => $this->getCode(), 'message' => $this->getMessage()];
        if ($this->data !== null) {
            $error['data'] = $this->data;
        }
        return $error;
    }
}

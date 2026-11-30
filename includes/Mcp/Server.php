<?php

/**
 * The MCP server, independent of the transport: one JSON-RPC message in, one response out.
 *
 * HTTP (Endpoint) and STDIO (wp concierge serve) both feed it. Over HTTP every request is
 * independent; over STDIO the version negotiated by `initialize` is remembered for the
 * lines that follow, as the legacy protocol expects.
 */

declare(strict_types=1);

namespace Concierge\Mcp;

use Concierge\Connection;
use Concierge\Settings;

final class Server
{
    private ?string $stdio_version = null;

    /** @param array<string,string> $headers lower-cased names */
    public function __construct(
        private Connection $connection,
        private string $transport = 'http',
        private array $headers = [],
    ) {
    }

    /**
     * @return array{0:array<string,mixed>|list<array<string,mixed>>|null,1:int} the response (null: none) and the HTTP status
     */
    public function handle(mixed $message): array
    {
        if (is_array($message) && array_is_list($message) && $message !== []) {
            return $this->handle_batch($message);
        }
        if (!is_array($message)) {
            return [self::error_response(null, new RpcError(RpcError::INVALID_REQUEST, 'Invalid Request', null, 400)), 400];
        }
        return $this->handle_one($message);
    }

    /**
     * @param list<mixed> $messages
     * @return array{0:array<string,mixed>|list<array<string,mixed>>|null,1:int}
     */
    private function handle_batch(array $messages): array
    {
        $version = $this->headers['mcp-protocol-version'] ?? $this->stdio_version ?? Protocol::DEFAULT_LEGACY;
        if (Protocol::since($version, '2025-06-18')) {
            return [self::error_response(null, new RpcError(RpcError::INVALID_REQUEST, 'JSON-RPC batches are not supported by this protocol version.', null, 400)), 400];
        }
        $responses = [];
        foreach ($messages as $message) {
            [$response] = is_array($message) ? $this->handle_one($message) : [self::error_response(null, new RpcError(RpcError::INVALID_REQUEST, 'Invalid Request'))];
            if ($response !== null) {
                $responses[] = $response;
            }
        }
        return $responses === [] ? [null, 202] : [$responses, 200];
    }

    /**
     * @param array<string,mixed> $message
     * @return array{0:array<string,mixed>|null,1:int}
     */
    private function handle_one(array $message): array
    {
        $has_id = array_key_exists('id', $message);
        $id = $has_id ? $message['id'] : null;

        // A client's response to something we never ask (we send no server→client requests).
        if (!isset($message['method']) && (isset($message['result']) || isset($message['error']))) {
            return [null, 202];
        }
        if (($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)
            || ($has_id && !is_string($id) && !is_int($id))) {
            return [self::error_response($id, new RpcError(RpcError::INVALID_REQUEST, 'Invalid Request', null, 400)), 400];
        }
        $method = $message['method'];
        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return [self::error_response($id, new RpcError(RpcError::INVALID_PARAMS, 'params must be an object', null, 400)), 400];
        }

        try {
            $negotiated = $this->negotiate($method, $params);
            if (!$has_id) {
                return [null, 202];
            }
            $result = $this->dispatch($method, $params, $negotiated);
            if ($negotiated->modern) {
                $result = $this->decorate($method, $result);
            }
            return [['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new \stdClass() : $result], 200];
        } catch (RpcError $e) {
            if (!$has_id) {
                return [null, $e->http_status >= 400 ? $e->http_status : 202];
            }
            return [self::error_response($id, $e), $e->http_status];
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('Concierge MCP: ' . $e); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
            return [self::error_response($id, new RpcError(RpcError::INTERNAL_ERROR, 'Internal error', null, 500)), 500];
        }
    }

    /** @param array<string,mixed> $params */
    private function negotiate(string $method, array $params): Negotiated
    {
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];

        if ($method === 'initialize') {
            $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
            $version = in_array($requested, Protocol::LEGACY, true) ? $requested : Protocol::LATEST_LEGACY;
            if ($this->transport === 'stdio') {
                $this->stdio_version = $version;
            }
            return new Negotiated(
                $version,
                false,
                is_array($params['capabilities'] ?? null) ? $params['capabilities'] : [],
                is_array($params['clientInfo'] ?? null) ? $params['clientInfo'] : [],
            );
        }

        if (array_key_exists(Protocol::META_VERSION, $meta)) {
            $version = is_string($meta[Protocol::META_VERSION]) ? $meta[Protocol::META_VERSION] : '';
            if (!Protocol::is_modern($version)) {
                throw new RpcError(RpcError::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version', [
                    'supported' => Protocol::supported(),
                    'requested' => $version,
                ], 400);
            }
            if (!is_array($meta[Protocol::META_CAPABILITIES] ?? null)) {
                throw new RpcError(RpcError::INVALID_PARAMS, 'Missing _meta["' . Protocol::META_CAPABILITIES . '"]', null, 400);
            }
            if ($this->transport === 'http') {
                $this->check_headers($version, $method, $params);
            }
            return new Negotiated(
                $version,
                true,
                $meta[Protocol::META_CAPABILITIES],
                is_array($meta[Protocol::META_CLIENT] ?? null) ? $meta[Protocol::META_CLIENT] : [],
            );
        }

        $version = $this->headers['mcp-protocol-version'] ?? $this->stdio_version ?? Protocol::DEFAULT_LEGACY;
        if (Protocol::is_modern($version)) {
            throw new RpcError(RpcError::INVALID_PARAMS, 'Requests for ' . $version . ' must carry _meta["' . Protocol::META_VERSION . '"]', null, 400);
        }
        if (!in_array($version, Protocol::LEGACY, true)) {
            throw new RpcError(RpcError::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version', [
                'supported' => Protocol::supported(),
                'requested' => $version,
            ], 400);
        }
        return new Negotiated($version, false);
    }

    /**
     * 2026-07-28: the routing headers must repeat what the body says.
     *
     * @param array<string,mixed> $params
     */
    private function check_headers(string $version, string $method, array $params): void
    {
        $expect = ['mcp-protocol-version' => $version, 'mcp-method' => $method];
        $name = match ($method) {
            'tools/call', 'prompts/get' => $params['name'] ?? null,
            'resources/read' => $params['uri'] ?? null,
            default => null,
        };
        if (is_string($name)) {
            $expect['mcp-name'] = $name;
        }
        foreach ($expect as $header => $value) {
            if (!isset($this->headers[$header])) {
                throw new RpcError(RpcError::HEADER_MISMATCH, sprintf('Missing required header %s', $header), null, 400);
            }
            $sent = self::decode_header($this->headers[$header]);
            if ($sent !== $value) {
                throw new RpcError(RpcError::HEADER_MISMATCH, sprintf("Header mismatch: %s header value '%s' does not match body value '%s'", $header, $sent, $value), null, 400);
            }
        }
    }

    /** Values that are not plain ASCII travel as =?base64?…?=. */
    private static function decode_header(string $value): string
    {
        if (preg_match('/^=\?base64\?(.*)\?=$/', $value, $m)) {
            $decoded = base64_decode($m[1], true);
            return $decoded === false ? $value : $decoded;
        }
        return $value;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function dispatch(string $method, array $params, Negotiated $negotiated): array
    {
        $connection = $this->connection->with_client($negotiated->client_capabilities, $negotiated->version);
        // The kill switch: while AI access is paused, only the handshake and ping answer.
        if (!Settings::get('enabled') && !in_array($method, ['initialize', 'server/discover', 'ping'], true)) {
            throw new RpcError(-32000, 'AI access to this site is paused by its owner. Try again later.', ['reason' => 'concierge_paused'], $negotiated->modern ? 503 : 200);
        }
        return match ($method) {
            'initialize' => $negotiated->modern
                ? throw new RpcError(RpcError::METHOD_NOT_FOUND, 'initialize is not part of ' . $negotiated->version, null, 404)
                : [
                    'protocolVersion' => $negotiated->version,
                    'capabilities' => Protocol::capabilities($negotiated->version),
                    'serverInfo' => Protocol::server_info(),
                    'instructions' => Instructions::build(),
                ],
            'server/discover' => [
                'supportedVersions' => Protocol::supported(),
                'capabilities' => Protocol::capabilities($negotiated->version),
                'instructions' => Instructions::build(),
                'ttlMs' => HOUR_IN_SECONDS * 1000,
                'cacheScope' => 'public',
            ],
            'ping', 'logging/setLevel' => [],
            'tools/list' => Tools::list($params, $negotiated, $connection),
            'tools/call' => Tools::call($params, $negotiated, $connection),
            'resources/list' => Resources::list($negotiated, $connection),
            'resources/templates/list' => Resources::templates($negotiated),
            'resources/read' => Resources::read($params, $negotiated, $connection),
            'prompts/list' => Prompts::list($negotiated),
            'prompts/get' => Prompts::get($params, $negotiated),
            default => throw new RpcError(RpcError::METHOD_NOT_FOUND, 'Method not found: ' . $method, null, $negotiated->modern ? 404 : 200),
        };
    }

    /**
     * 2026-07-28 results: resultType everywhere, the server's identity in _meta, cache hints on lists.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function decorate(string $method, array $result): array
    {
        $result = ['resultType' => $result['resultType'] ?? 'complete'] + $result;
        $meta = is_array($result['_meta'] ?? null) ? $result['_meta'] : [];
        $meta[Protocol::META_SERVER] = ['name' => 'concierge', 'version' => CONCIERGE_VERSION];
        $result['_meta'] = $meta;
        if ($result['resultType'] === 'complete' && in_array($method, ['tools/list', 'prompts/list', 'resources/list', 'resources/templates/list', 'resources/read'], true)) {
            $result['ttlMs'] ??= $method === 'resources/read' ? 0 : 5 * MINUTE_IN_SECONDS * 1000;
            $result['cacheScope'] ??= 'private';
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private static function error_response(mixed $id, RpcError $error): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error->to_array()];
    }
}

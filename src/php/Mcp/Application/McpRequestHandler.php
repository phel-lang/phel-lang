<?php

declare(strict_types=1);

namespace Phel\Mcp\Application;

use Phel\Mcp\Domain\Protocol\JsonRpcError;
use Phel\Mcp\Domain\Protocol\ProtocolVersion;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Throwable;

use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function sprintf;

/**
 * Answers one decoded JSON-RPC message, transport-free.
 *
 * Dual-era (MCP `2026-07-28`, "Versioning"): a request whose `_meta` names
 * `2026-07-28` is served statelessly and its result carries `resultType`;
 * an `initialize` handshake selects a `2025-11-25` or `2025-06-18` session
 * for the rest of the process. Notifications and client responses get no
 * answer.
 *
 * @internal
 */
final class McpRequestHandler
{
    /** How long a client may cache `server/discover` and `tools/list`: the tool set never changes while the server runs. */
    private const int CACHE_TTL_MS = 3_600_000;

    /** The methods `dispatch()` serves after `initialize`. */
    private const array METHODS = ['ping', 'server/discover', 'tools/list', 'tools/call'];

    private const string INSTRUCTIONS = 'Phel is a Lisp that compiles to PHP. These tools work on one Phel project (phel mcp '
        . '--project-dir, or the project of its working directory). eval runs code in a fresh child process, so nothing '
        . "persists between calls: send the whole program each time. test and lint run the project's own commands. doc and "
        . 'analyze load project namespaces, which runs their top-level code, in a child process too. resolve, references, '
        . 'complete and explain only read. Positions are 1-based.';

    /** The version the `initialize` handshake agreed, or null before one. */
    private ?string $legacyVersion = null;

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly string $serverVersion,
    ) {}

    /**
     * @return array<string, mixed>|null the response, or null when the message needs none
     */
    public function handle(mixed $message, ?CancellationToken $cancellation = null): ?array
    {
        if (!is_array($message) || array_is_list($message)) {
            return self::errorResponse(null, JsonRpcError::invalidRequest('expected a JSON-RPC object (batches are not part of MCP)'));
        }

        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        if ($hasId && !is_string($id) && !is_int($id)) {
            return self::errorResponse(null, JsonRpcError::invalidRequest('"id" must be a string or an integer'));
        }

        if (($message['jsonrpc'] ?? null) !== '2.0') {
            return self::errorResponse($id, JsonRpcError::invalidRequest('"jsonrpc" must be "2.0"'));
        }

        $method = $message['method'] ?? null;
        if ($method === null && $hasId && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
            return null; // A response to a request the server never sends.
        }

        if (!is_string($method) || $method === '') {
            return self::errorResponse($id, JsonRpcError::invalidRequest('"method" must be a non-empty string'));
        }

        if (!$hasId) {
            return null; // A notification: `notifications/initialized`, `notifications/cancelled`, ...
        }

        try {
            $params = $message['params'] ?? [];
            if (!is_array($params) || ($params !== [] && array_is_list($params))) {
                throw JsonRpcError::invalidParams('"params" must be an object');
            }

            /** @var array<string, mixed> $params */
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->dispatch($method, $params, $cancellation ?? CancellationToken::none())];
        } catch (JsonRpcError $error) {
            return self::errorResponse($id, $error);
        } catch (Throwable $throwable) {
            return self::errorResponse($id, JsonRpcError::internalError($throwable->getMessage()));
        }
    }

    /**
     * An error to a request whose id cannot be read carries no `id`: both MCP
     * schemas omit it rather than send null.
     *
     * @return array<string, mixed>
     */
    public static function errorResponse(int|string|null $id, JsonRpcError $error): array
    {
        return $id === null
            ? ['jsonrpc' => '2.0', 'error' => $error->toArray()]
            : ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error->toArray()];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>|object
     */
    private function dispatch(string $method, array $params, CancellationToken $cancellation): array|object
    {
        if ($method === 'initialize') {
            return $this->initialize($params);
        }

        // An unknown method is -32601 whatever `_meta` says: the version rules
        // only apply to methods the server has.
        if (!in_array($method, self::METHODS, true)) {
            throw JsonRpcError::methodNotFound($method);
        }

        $modern = $this->isModernRequest($method, $params);
        if ($modern && $method === 'ping') {
            // The 2026-07-28 revision has no ping; legacy sessions keep it.
            throw JsonRpcError::methodNotFound($method);
        }

        $result = match ($method) {
            'ping' => [],
            'server/discover' => $this->discover(),
            'tools/list' => $this->listTools($modern),
            default => $this->callTool($params, $cancellation),
        };

        if (!$modern) {
            return $result === [] ? (object) [] : $result;
        }

        return ['resultType' => 'complete', ...$result, '_meta' => [ProtocolVersion::META_SERVER_INFO => $this->serverInfo()]];
    }

    /**
     * Which era serves the request. The `2026-07-28` `_meta` keys are
     * required on every request outside a legacy session (-32602 without
     * them); a version the server does not speak is -32022.
     *
     * @param array<string, mixed> $params
     */
    private function isModernRequest(string $method, array $params): bool
    {
        $meta = $params['_meta'] ?? null;
        $version = is_array($meta) ? ($meta[ProtocolVersion::META_PROTOCOL_VERSION] ?? null) : null;

        if ($version === null) {
            if ($this->legacyVersion !== null || $method === 'ping') {
                return false;
            }

            throw JsonRpcError::invalidParams(sprintf(
                'Missing "_meta"."%s": send it on every request (MCP %s) or open the session with "initialize".',
                ProtocolVersion::META_PROTOCOL_VERSION,
                ProtocolVersion::LATEST,
            ));
        }

        if (!is_string($version)) {
            throw JsonRpcError::invalidParams(sprintf('"_meta"."%s" must be a string.', ProtocolVersion::META_PROTOCOL_VERSION));
        }

        if (ProtocolVersion::isModern($version)) {
            if (!is_array($meta[ProtocolVersion::META_CLIENT_CAPABILITIES] ?? null)) {
                throw JsonRpcError::invalidParams(sprintf('Missing "_meta"."%s".', ProtocolVersion::META_CLIENT_CAPABILITIES));
            }

            return true;
        }

        if ($this->legacyVersion !== null && in_array($version, ProtocolVersion::LEGACY, true)) {
            return false;
        }

        throw JsonRpcError::unsupportedProtocolVersion($version);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        if (!is_string($requested)) {
            throw JsonRpcError::invalidParams('"protocolVersion" must be a string.');
        }

        $this->legacyVersion = ProtocolVersion::negotiateLegacy($requested);

        return [
            'protocolVersion' => $this->legacyVersion,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => $this->serverInfo(),
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        return [
            'supportedVersions' => ProtocolVersion::MODERN,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'instructions' => self::INSTRUCTIONS,
            'ttlMs' => self::CACHE_TTL_MS,
            'cacheScope' => 'public',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listTools(bool $modern): array
    {
        $result = ['tools' => $this->tools->definitions()];

        return $modern ? $result + ['ttlMs' => self::CACHE_TTL_MS, 'cacheScope' => 'public'] : $result;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function callTool(array $params, CancellationToken $cancellation): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name)) {
            throw JsonRpcError::invalidParams('"name" must name a tool.');
        }

        $tool = $this->tools->find($name);
        if (!$tool instanceof ToolInterface) {
            throw JsonRpcError::invalidParams(sprintf('Unknown tool: %s. Tools: %s.', $name, implode(', ', $this->tools->names())));
        }

        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw JsonRpcError::invalidParams('"arguments" must be an object.');
        }

        /** @var array<string, mixed> $arguments */
        return $this->runTool($tool, $arguments, $cancellation)->toArray();
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function runTool(ToolInterface $tool, array $arguments, CancellationToken $cancellation): ToolResult
    {
        $unknown = array_diff(array_keys($arguments), ToolRegistry::argumentNames($tool));
        if ($unknown !== []) {
            return ToolResult::failureMessage(sprintf(
                'Unknown argument %s for tool "%s". Arguments: %s.',
                implode(', ', array_map(static fn(int|string $key): string => '"' . $key . '"', $unknown)),
                $tool->name(),
                implode(', ', ToolRegistry::argumentNames($tool)),
            ));
        }

        try {
            return $tool->call(new ToolArguments($arguments), $cancellation);
        } catch (InvalidToolArgumentException $invalid) {
            return ToolResult::failureMessage($invalid->getMessage());
        } catch (Throwable $throwable) {
            return ToolResult::failureMessage(sprintf('The %s tool failed: %s', $tool->name(), $throwable->getMessage()));
        }
    }

    /**
     * @return array{name: string, title: string, version: string}
     */
    private function serverInfo(): array
    {
        return ['name' => 'phel', 'title' => 'Phel', 'version' => $this->serverVersion];
    }
}

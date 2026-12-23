<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Convert;

use function basename;
use function dirname;
use function in_array;
use function parse_url;
use function preg_match;
use function preg_replace_callback;
use function rawurldecode;
use function rawurlencode;
use function realpath;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;

/**
 * Bi-directional file URI <-> filesystem path conversion, with a tolerant
 * stance on path-style URIs so editors that accept either form keep working.
 *
 * @internal
 */
final class UriConverter
{
    /** @var array<string, string> */
    private array $clientRoots = [];

    /** @var array<string, string> the URI of each open document by its real path */
    private array $openDocuments = [];

    /**
     * An editor may open a project through a symbolic link. The index holds real
     * paths, and an answer needs the path that the editor knows.
     *
     * @param list<string> $roots
     */
    public function rememberRoots(array $roots): void
    {
        $this->clientRoots = [];
        foreach ($roots as $root) {
            $real = realpath($root);
            if ($real !== false && $real !== $root) {
                $this->clientRoots[$real] = rtrim($root, '/\\');
            }
        }
    }

    /**
     * An editor applies an answer to the document with the same URI, so a file
     * that is open keeps the one it was opened with.
     *
     * @param list<string> $uris
     * @param string       $current the document of the request; it counts when a file is open twice, by a link and by its path
     *
     * @return array<string, string> the URI of each document by its real path
     */
    public function rememberDocuments(array $uris, string $current = ''): array
    {
        $this->openDocuments = [];
        foreach ($uris as $uri) {
            $this->openDocuments[$this->toRealPath($uri)] = $uri;
        }

        if (in_array($current, $uris, true)) {
            $this->openDocuments[$this->toRealPath($current)] = $current;
        }

        return $this->openDocuments;
    }

    /**
     * Also for a new document, which has no file yet and maybe no directory.
     * `untitled:Untitled-1` stays as it is.
     */
    public function toRealPath(string $uri): string
    {
        $path = $this->toFilePath($uri);
        if ($this->hasScheme($path)) {
            return $path;
        }

        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }

        $directory = dirname($path);

        return $directory === $path ? $path : rtrim($this->toRealPath($directory), '/\\') . DIRECTORY_SEPARATOR . basename($path);
    }

    public function toFilePath(string $uri): string
    {
        if ($this->isFileUri($uri)) {
            $parsed = parse_url($uri);
            if ($parsed !== false && isset($parsed['path'])) {
                $path = rawurldecode($parsed['path']);
                $host = strtolower($parsed['host'] ?? '');
                if (($host === '' || $host === 'localhost') && preg_match('/^\/[A-Za-z]:\//', $path) === 1) {
                    return substr($path, 1);
                }

                return $path;
            }
        }

        return $uri;
    }

    public function fromFilePath(string $path): string
    {
        if (str_starts_with($path, 'file://')) {
            return $path;
        }

        $normalized = str_replace('\\', '/', $path);

        if (preg_match('/^[A-Za-z]:\//', $normalized)) {
            // Windows drive: file:///C:/path
            return 'file:///' . $this->encodePath($normalized);
        }

        if (!str_starts_with($normalized, '/')) {
            $normalized = '/' . $normalized;
        }

        return 'file://' . $this->encodePath($normalized);
    }

    public function isFileUri(string $uri): bool
    {
        $prefix = 'file://';
        return strlen($uri) >= strlen($prefix) && strtolower(substr($uri, 0, strlen($prefix))) === $prefix;
    }

    /**
     * Accept either a file URI or a plain filesystem path and return a URI
     * shape suitable for sending to the LSP client. Keeps handlers free of
     * the `isFileUri($x) ? $x : fromFilePath($x)` ternary sprinkle.
     */
    public function toClientUri(string $uriOrPath): string
    {
        if ($uriOrPath === '' || $this->hasScheme($uriOrPath)) {
            return $uriOrPath;
        }

        return $this->uriOfOpenDocument($uriOrPath) ?? $this->fromFilePath($this->toClientPath($uriOrPath));
    }

    /**
     * `untitled:Untitled-1` names a document without a file, `C:/app` is a path.
     */
    private function hasScheme(string $uriOrPath): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9+.\-]+:/', $uriOrPath) === 1;
    }

    private function uriOfOpenDocument(string $path): ?string
    {
        if ($this->openDocuments === []) {
            return null;
        }

        return $this->openDocuments[$path] ?? $this->openDocuments[realpath($path)] ?? null;
    }

    private function toClientPath(string $path): string
    {
        foreach ($this->clientRoots as $real => $root) {
            if (str_starts_with($path, $real . DIRECTORY_SEPARATOR)) {
                return $root . substr($path, strlen($real));
            }
        }

        return $path;
    }

    private function encodePath(string $path): string
    {
        $encoded = preg_replace_callback('/[^A-Za-z0-9_\-.~\/:]/', static fn(array $matches): string => rawurlencode($matches[0]), $path);

        return $encoded ?? $path;
    }
}

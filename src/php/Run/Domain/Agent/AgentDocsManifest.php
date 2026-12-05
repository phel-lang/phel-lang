<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function array_keys;
use function array_merge;
use function is_array;
use function is_string;
use function ksort;

/**
 * Record of what `agent-install` last wrote: the bundled docs version, each
 * installed `.agents/` path against the hash of the file **as shipped**, and
 * each tool config file that got a `phel` MCP entry.
 *
 * The shipped hash is what makes an incremental sync possible. A file whose
 * current contents still hash to the recorded value is untouched since we wrote
 * it and is safe to refresh; anything else the user has edited.
 *
 * @internal
 */
final readonly class AgentDocsManifest
{
    /**
     * @param array<string, string>           $files relative path => hash of the file as shipped
     * @param array<string, McpInstallRecord> $mcp   tool config path => what the install created there
     */
    public function __construct(
        public string $version,
        public array $files,
        public array $mcp = [],
    ) {}

    public static function empty(): self
    {
        return new self('', []);
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $version = $raw['version'] ?? '';
        $rawFiles = $raw['files'] ?? [];
        $rawMcp = $raw['mcp'] ?? [];

        $files = [];
        if (is_array($rawFiles)) {
            foreach ($rawFiles as $path => $hash) {
                if (is_string($path) && is_string($hash)) {
                    $files[$path] = $hash;
                }
            }
        }

        $mcp = [];
        if (is_array($rawMcp)) {
            foreach ($rawMcp as $path => $record) {
                if (is_string($path) && is_array($record)) {
                    $mcp[$path] = McpInstallRecord::fromArray($record);
                }
            }
        }

        return new self(is_string($version) ? $version : '', $files, $mcp);
    }

    /**
     * The `mcp` key appears only once an entry is installed, so a manifest
     * written without `--mcp` keeps the shape older releases wrote.
     *
     * @return array{version: string, files: array<string, string>, mcp?: array<string, array{createdFile: bool, createdContainer: bool, createdDirectory: bool, createdEntry: bool, emptyOriginal?: string}>}
     */
    public function toArray(): array
    {
        $files = $this->files;
        ksort($files);

        $array = ['version' => $this->version, 'files' => $files];
        if ($this->mcp !== []) {
            $mcp = [];
            foreach ($this->mcp as $path => $record) {
                $mcp[$path] = $record->toArray();
            }

            ksort($mcp);
            $array['mcp'] = $mcp;
        }

        return $array;
    }

    /**
     * The hash of $relativePath as we shipped it, or null when we never wrote it.
     */
    public function shippedHash(string $relativePath): ?string
    {
        return $this->files[$relativePath] ?? null;
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_keys($this->files);
    }

    /**
     * @param array<string, string> $files
     */
    public function with(string $version, array $files): self
    {
        // Merged, not replaced: a run without `--with-examples` must not forget
        // that an earlier run installed `examples/`, or uninstall would orphan it.
        return new self($version, array_merge($this->files, $files), $this->mcp);
    }

    /**
     * The record of the `phel` entry in $configPath, or null when the manifest
     * does not say one was installed there.
     */
    public function mcpRecord(string $configPath): ?McpInstallRecord
    {
        return $this->mcp[$configPath] ?? null;
    }

    public function withMcp(string $configPath, McpInstallRecord $record): self
    {
        return new self($this->version, $this->files, array_merge($this->mcp, [$configPath => $record]));
    }

    public function withoutMcp(string $configPath): self
    {
        $mcp = $this->mcp;
        unset($mcp[$configPath]);

        return new self($this->version, $this->files, $mcp);
    }

    /**
     * What is left once the docs are removed: the MCP records, which belong to
     * files outside `.agents/`.
     */
    public function withoutDocs(): self
    {
        return new self('', [], $this->mcp);
    }
}

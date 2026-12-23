<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function array_merge;
use function is_array;
use function is_string;
use function ksort;
use function str_contains;

/**
 * Record of what `agent-install` last wrote: the bundled docs version, each
 * installed `.agents/` path and skill file against the hash of the file **as
 * shipped**, and each tool config file that got a `phel` MCP entry.
 *
 * A file whose current contents still hash to the recorded value is untouched
 * since we wrote it and is safe to refresh or remove; anything else the user has
 * edited. The record comes with the repository, so anybody can have written it.
 *
 * @internal
 */
final readonly class AgentDocsManifest
{
    /**
     * @param array<string, string>           $files  relative path => hash of the file as shipped
     * @param array<string, McpInstallRecord> $mcp    tool config path => what the install created there
     * @param array<string, string>           $skills skill file in the project => hash of the file as shipped
     */
    public function __construct(
        public string $version,
        public array $files,
        public array $mcp = [],
        public array $skills = [],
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
        $rawMcp = $raw['mcp'] ?? [];

        $mcp = [];
        if (is_array($rawMcp)) {
            foreach ($rawMcp as $path => $record) {
                if (is_string($path) && is_array($record)) {
                    $mcp[$path] = McpInstallRecord::fromArray($record);
                }
            }
        }

        return new self(
            is_string($version) ? $version : '',
            self::hashes($raw['files'] ?? []),
            $mcp,
            self::hashes($raw['skills'] ?? []),
        );
    }

    /**
     * The `mcp` and `skills` keys appear only once there is something to say.
     *
     * @return array{version: string, files: array<string, string>, skills?: array<string, string>, mcp?: array<string, array{createdFile: bool, createdContainer: bool, createdDirectory: bool, createdEntry: bool, emptyOriginal?: string}>}
     */
    public function toArray(): array
    {
        $files = $this->files;
        ksort($files);

        $array = ['version' => $this->version, 'files' => $files];
        if ($this->skills !== []) {
            $skills = $this->skills;
            ksort($skills);
            $array['skills'] = $skills;
        }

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

    public function isEmpty(): bool
    {
        return $this->version === '' && $this->files === [] && $this->mcp === [] && $this->skills === [];
    }

    /**
     * @param array<string, string> $files
     */
    public function with(string $version, array $files): self
    {
        // Merged, not replaced: a run without `--with-examples` must not forget
        // that an earlier run installed `examples/`, or uninstall would orphan it.
        return new self($version, array_merge($this->files, $files), $this->mcp, $this->skills);
    }

    public function withSkill(string $path, string $hash): self
    {
        return new self($this->version, $this->files, $this->mcp, array_merge($this->skills, [$path => $hash]));
    }

    public function withoutSkill(string $path): self
    {
        $skills = $this->skills;
        unset($skills[$path]);

        return new self($this->version, $this->files, $this->mcp, $skills);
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
        return new self($this->version, $this->files, array_merge($this->mcp, [$configPath => $record]), $this->skills);
    }

    public function withoutMcp(string $configPath): self
    {
        $mcp = $this->mcp;
        unset($mcp[$configPath]);

        return new self($this->version, $this->files, $mcp, $this->skills);
    }

    /**
     * What is left once the docs are removed: the records of files outside
     * `.agents/`.
     */
    public function withoutDocs(): self
    {
        return new self('', [], $this->mcp, $this->skills);
    }

    /**
     * @return array<string, string>
     */
    private static function hashes(mixed $raw): array
    {
        $hashes = [];
        foreach (is_array($raw) ? $raw : [] as $path => $hash) {
            // The file functions of PHP throw for a path with a null byte.
            if (is_string($path) && is_string($hash) && !str_contains($path, "\0")) {
                $hashes[$path] = $hash;
            }
        }

        return $hashes;
    }
}

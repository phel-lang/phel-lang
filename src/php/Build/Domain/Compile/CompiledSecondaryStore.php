<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Shared\PathContainment;

use function realpath;

/**
 * In-memory hand-off of compiled `(in-ns ...)` secondaries from the build-time
 * `(load ...)` evaluation to the {@see SecondaryFileHarvester}.
 *
 * Secondaries must be compiled while the primary's `(load ...)` runs, because
 * that is the only point the registry is warm in the right order (recompiling
 * one standalone afterwards re-runs macro expansion against a partial registry
 * and fails).
 *
 * It is open while a build runs. `*build-mode*` does not tell: it is on for
 * every `(load ...)`, also in a program or a REPL.
 *
 * @internal
 */
final class CompiledSecondaryStore
{
    /** @var array<string, string>|null file => compiled PHP (with preamble) */
    private ?array $compiledByFile = null;

    public function __construct(
        private readonly PathContainment $paths = new PathContainment(),
    ) {}

    public function open(): void
    {
        $this->compiledByFile = [];
    }

    public function close(): void
    {
        $this->compiledByFile = null;
    }

    public function isOpen(): bool
    {
        return $this->compiledByFile !== null;
    }

    public function put(string $sourcePath, string $phpCode): void
    {
        if ($this->compiledByFile !== null) {
            $this->compiledByFile[$this->file($sourcePath)] = $phpCode;
        }
    }

    public function get(string $sourcePath): ?string
    {
        return $this->compiledByFile[$this->file($sourcePath)] ?? null;
    }

    /**
     * `(load ...)` and a directory scan can come to a file by different paths,
     * through a link or with a `..` in it.
     */
    private function file(string $path): string
    {
        return $this->paths->comparable(realpath($path) ?: $path);
    }
}

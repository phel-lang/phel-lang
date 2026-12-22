<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Shared\PathContainment;

/**
 * In-memory hand-off of compiled `(in-ns ...)` secondaries from the build-time
 * `(load ...)` evaluation to the {@see SecondaryFileHarvester}.
 *
 * Secondaries must be compiled while the primary's `(load ...)` runs, because
 * that is the only point the registry is warm in the right order (recompiling
 * one standalone afterwards re-runs macro expansion against a partial registry
 * and fails).
 *
 * @internal
 */
final class CompiledSecondaryStore
{
    /** @var array<string, string> source path => compiled PHP (with preamble) */
    private array $compiledBySource = [];

    public function __construct(
        private readonly PathContainment $paths = new PathContainment(),
    ) {}

    public function put(string $sourcePath, string $phpCode): void
    {
        $this->compiledBySource[$this->paths->comparable($sourcePath)] = $phpCode;
    }

    public function get(string $sourcePath): ?string
    {
        return $this->compiledBySource[$this->paths->comparable($sourcePath)] ?? null;
    }
}

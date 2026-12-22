<?php

declare(strict_types=1);

namespace Phel\Build\Application;

/**
 * A file that {@see LoadedSources} follows from its first form to its last.
 *
 * @internal
 */
final class LoadingFile
{
    /** @var array<string, string> the parts it has loaded so far, by path, with the hash of each */
    public array $loads = [];

    /**
     * @param array<string, string> $loadedBefore the parts of its namespace that were there before it
     */
    public function __construct(
        public readonly string $namespace,
        public readonly string $path,
        public readonly string $hash,
        public readonly bool $isPrimary,
        public readonly array $loadedBefore,
        public readonly int $optimizationLevel,
    ) {}
}

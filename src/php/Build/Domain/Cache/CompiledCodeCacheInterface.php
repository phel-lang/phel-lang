<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Cache;

/**
 * Contract for the compiled-code cache. Lives in Domain so the evaluator can
 * depend on the abstraction instead of the Infrastructure concrete.
 *
 * @internal
 */
interface CompiledCodeCacheInterface
{
    /**
     * The entry of a file, null when it was not compiled for this key.
     */
    public function find(string $sourcePath, string $namespace, string $key): ?CompiledEntry;

    public function put(string $sourcePath, string $namespace, CompiledEntry $entry, string $phpCode): void;

    public function remove(string $sourcePath, string $namespace): void;

    /**
     * Where the compiled PHP of a source file is, or would be.
     */
    public function getCompiledPath(string $sourcePath, string $namespace): string;
}

<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Cache;

/**
 * @internal
 */
interface NamespaceCacheInterface
{
    public function get(string $file): ?NamespaceCacheEntry;

    public function put(string $file, NamespaceCacheEntry $entry): void;

    public function save(): void;
}

<?php

declare(strict_types=1);

namespace PhelTest\Support;

use Phel\Build\Domain\Cache\NamespaceCacheEntry;
use Phel\Build\Domain\Cache\NamespaceCacheInterface;

final class NullNamespaceCache implements NamespaceCacheInterface
{
    public function get(string $file): ?NamespaceCacheEntry
    {
        return null;
    }

    public function put(string $file, NamespaceCacheEntry $entry): void
    {
        // No-op
    }

    public function save(): void
    {
        // No-op
    }
}

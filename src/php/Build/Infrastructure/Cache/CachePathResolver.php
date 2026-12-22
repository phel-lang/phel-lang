<?php

declare(strict_types=1);

namespace Phel\Build\Infrastructure\Cache;

use function md5;
use function str_replace;
use function substr;

/**
 * @internal
 */
final readonly class CachePathResolver
{
    public function __construct(
        private string $cacheDir,
    ) {}

    public function compiledPath(string $namespace, string $sourcePath): string
    {
        $sourceFingerprint = substr(md5($sourcePath), 0, 8);

        return $this->cacheDir . '/compiled/' . str_replace(['\\', '/'], '_', $namespace) . '__' . $sourceFingerprint . '.php';
    }
}

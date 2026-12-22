<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Shared\CompiledFile;

/**
 * @internal
 */
interface FileCompilerInterface
{
    /**
     * @param int|null $optimizationLevel `null` falls back to the implementation's configured default
     * @param bool     $enableCache       take the code from the compile cache when it has the right one
     */
    public function compileFile(
        string $src,
        string $dest,
        bool $enableSourceMaps,
        ?int $optimizationLevel = null,
        bool $enableCache = false,
    ): CompiledFile;
}

<?php

declare(strict_types=1);

namespace Phel\Run;

use Gacela\Framework\AbstractConfig;
use Phel\Config\PhelConfig;
use Phel\Shared\CompileOptions;
use Phel\Shared\OptimizationLevel;

use function dirname;

/**
 * @internal
 */
final class RunConfig extends AbstractConfig
{
    public function getReplStartupFile(): string
    {
        // Lives outside `src/` so the default `srcDirs = ['src']` walk
        // never picks up the bundled REPL bootstrap as a primary
        // `(ns user)` definition for downstream projects dogfooding Phel.
        // No `..` in the path: a PHAR has the file under it, but a scan of the
        // directory finds nothing, and the REPL started without its helpers.
        return dirname(__DIR__, 3) . '/resources/repl/startup.phel';
    }

    public function getOptimizationLevel(): int
    {
        return OptimizationLevel::resolve($this->get(PhelConfig::OPTIMIZATION_LEVEL, CompileOptions::DEFAULT_OPTIMIZATION_LEVEL));
    }
}

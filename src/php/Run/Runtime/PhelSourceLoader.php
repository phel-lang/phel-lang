<?php

declare(strict_types=1);

namespace Phel\Run\Runtime;

use Phel\Build\BuildFacade;

/**
 * @internal
 */
final class PhelSourceLoader
{
    public static function load(string $sourcePath): void
    {
        if (BuildFacade::isBuildMode()) {
            // Leave it on: `phel build` compiles the rest of the primary after
            // this file, and its next `(load ...)` must find the source again,
            // not a precompiled sibling.
            new BuildFacade()->evalFile($sourcePath);

            return;
        }

        // A program goes on to run what it loads, and a call in this file has
        // to see a later redefinition. Build mode alone would pin it (#4279).
        $previous = BuildFacade::enterDependencyLoad();
        BuildFacade::enableBuildMode();
        try {
            new BuildFacade()->evalFile($sourcePath);
        } finally {
            BuildFacade::disableBuildMode();
            BuildFacade::leaveDependencyLoad($previous);
        }
    }
}

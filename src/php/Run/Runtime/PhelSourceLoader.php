<?php

declare(strict_types=1);

namespace Phel\Run\Runtime;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Shared\CompilerConstants;
use Phel\Shared\FrameworkNamespaces;

use function is_string;

/**
 * @internal
 */
final class PhelSourceLoader
{
    public static function load(string $sourcePath): void
    {
        $isBuildMode = BuildFacade::isBuildMode();
        $isDependencyLoad = BuildFacade::isLoadingDependencies();
        if ($isBuildMode && !$isDependencyLoad) {
            // Leave it on: `phel build` compiles the rest of the primary after
            // this file, and its next `(load ...)` must find the source again,
            // not a precompiled sibling.
            new BuildFacade()->evalFile($sourcePath);

            return;
        }

        // A program goes on to run what it loads, and a call in this file has
        // to see a later redefinition. Build mode alone pins it (#4279), which
        // is right for the library: some of its functions take half the time.
        BuildFacade::leaveDependencyLoad(!self::isLoadedByLibrary());
        BuildFacade::enableBuildMode();
        try {
            new BuildFacade()->evalFile($sourcePath);
        } finally {
            if (!$isBuildMode) {
                BuildFacade::disableBuildMode();
            }

            BuildFacade::leaveDependencyLoad($isDependencyLoad);
        }
    }

    private static function isLoadedByLibrary(): bool
    {
        $namespace = Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, '*ns*');

        return is_string($namespace) && FrameworkNamespaces::isPhel($namespace);
    }
}

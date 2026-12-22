<?php

declare(strict_types=1);

namespace Phel\Run\Runtime;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Command\CommandFacade;
use Phel\Compiler\CompilerFacade;
use Phel\Lang\LoadClasspath;
use Phel\Shared\CompilerConstants;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\LoadedSourceLocator;
use Phel\Shared\NamespaceFiles;
use RuntimeException;

use function is_string;
use function sprintf;
use function str_ends_with;

/**
 * Runs what a `(load path)` form names. Compiled code calls it.
 *
 * @internal
 */
final class PhelSourceLoader
{
    /**
     * @param string|null $artifactDirectory of the file with the `ns` form when that comes from a build
     * @param string|null $callerFile        the source with the form, in all other code
     */
    public static function load(
        string $namespace,
        string $path,
        ?string $artifactDirectory = null,
        ?string $callerFile = null,
    ): null {
        $isBuildMode = BuildFacade::isBuildMode();
        if ($artifactDirectory !== null && !$isBuildMode) {
            NamespaceFiles::start($namespace, $artifactDirectory, isBuilt: true);
        }

        // A build has to run the source: it writes what that compiles to.
        $extensions = $isBuildMode ? ['.phel'] : ['.php', '.phel'];
        // A built app does not run the sources that may lie beside it.
        $locator = new LoadedSourceLocator(NamespaceFiles::isBuilt($namespace) ? null : self::sourceDirectories(...));
        $file = $locator->locate($namespace, $path, NamespaceFiles::directoryOf($namespace), $callerFile, $extensions);
        if ($file === null) {
            throw new RuntimeException(sprintf('Cannot locate %s for (load ...)', $path));
        }

        if (str_ends_with($file, '.php')) {
            /** @psalm-suppress UnresolvableInclude */
            require_once $file;

            return null;
        }

        NamespaceFiles::noteLoad($namespace, $path, $file, $callerFile);
        $environment = new CompilerFacade()->getGlobalEnvironment();
        $previousNamespace = $environment->getNs();
        try {
            self::evaluate($file, $isBuildMode);
            if ($environment->getNs() !== $namespace) {
                throw new RuntimeException(sprintf(
                    'File %s must use (in-ns %s) to join the caller namespace, but found (in-ns %s) or (ns ...)',
                    $file,
                    $namespace,
                    $environment->getNs(),
                ));
            }
        } finally {
            $environment->setNs($previousNamespace);
        }

        return null;
    }

    /**
     * A command that runs one namespace publishes them, `phel test` does not.
     *
     * @return list<string>
     */
    private static function sourceDirectories(): array
    {
        $published = LoadClasspath::read();

        return $published === [] ? new CommandFacade()->getAllPhelDirectories() : $published;
    }

    private static function evaluate(string $file, bool $isBuildMode): void
    {
        $isDependencyLoad = BuildFacade::isLoadingDependencies();
        if ($isBuildMode && !$isDependencyLoad) {
            // Leave it on: `phel build` compiles the rest of the primary after
            // this file, and its next `(load ...)` must find the source again,
            // not a precompiled sibling.
            new BuildFacade()->evalFile($file);

            return;
        }

        // A program goes on to run what it loads, and a call in this file has
        // to see a later redefinition. Build mode alone pins it (#4279), which
        // is right for the library: some of its functions take half the time.
        BuildFacade::leaveDependencyLoad(!self::isLoadedByLibrary());
        BuildFacade::enableBuildMode();
        try {
            new BuildFacade()->evalFile($file);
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

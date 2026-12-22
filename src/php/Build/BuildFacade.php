<?php

declare(strict_types=1);

namespace Phel\Build;

use Gacela\Framework\AbstractFacade;
use Gacela\Framework\Health\ModuleHealthCheckInterface;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Shared\BuildConstants;
use Phel\Shared\BuildOptions;
use Phel\Shared\CompiledFile;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\NamespaceInformation;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @extends AbstractFacade<BuildFactory>
 */
#[ServiceMap(method: 'getFactory', className: BuildFactory::class)]
final class BuildFacade extends AbstractFacade implements BuildFacadeInterface
{
    public static function enableBuildMode(): void
    {
        // Direct registry write avoids `Phel::__callStatic` reflection on
        // this hot path (fired twice per `(load ...)` call).
        Registry::getInstance()->addDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::BUILD_MODE,
            true,
        );
    }

    public static function disableBuildMode(): void
    {
        Registry::getInstance()->addDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::BUILD_MODE,
            false,
        );
    }

    public static function isBuildMode(): bool
    {
        return Registry::getInstance()->getDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::BUILD_MODE,
        ) === true;
    }

    /**
     * Marks the region in which an `ns` form evaluates the files its requires
     * resolve to, and returns the previous value so the caller can restore it.
     *
     * Nested requires are why the previous value is returned rather than
     * assumed false: the inner region must not clear the flag on the way out
     * and let the outer one start scanning again.
     *
     * {@see BuildConstants::LOADING_DEPENDENCIES} for why this is not build
     * mode.
     */
    public static function enterDependencyLoad(): bool
    {
        $previous = self::isLoadingDependencies();
        self::setLoadingDependencies(true);

        return $previous;
    }

    public static function leaveDependencyLoad(bool $previous): void
    {
        self::setLoadingDependencies($previous);
    }

    public static function isLoadingDependencies(): bool
    {
        return Registry::getInstance()->getDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::LOADING_DEPENDENCIES,
        ) === true;
    }

    public function refreshNamespaceScans(): void
    {
        $this->getFactory()->createNamespaceScanRefresher()->refresh();
    }

    /**
     * Extracts the namespace from a given file. It expects that the
     * first statement in the file is the 'ns statement.
     */
    public function getNamespaceFromFile(string $filename): NamespaceInformation
    {
        return $this->getFactory()
            ->createNamespaceExtractor()
            ->getNamespaceFromFile($filename);
    }

    /**
     * Extracts all namespaces from all Phel files in the given directories.
     * It expects that the first statement in the file is the 'ns statement.
     *
     * @param list<string> $directories The list of the directories
     *
     * @return list<NamespaceInformation>
     */
    public function getNamespaceFromDirectories(array $directories, bool $failOnInvalidNsForm = false): array
    {
        return $this->getFactory()
            ->createNamespaceExtractor()
            ->getNamespacesFromDirectories($directories, $failOnInvalidNsForm);
    }

    /**
     * Gets a list of all dependencies for a given list of namespaces. It first extracts all
     * namespaces from all Phel files in the give directories and then return a
     * topological sorted subset of this namespace information.
     *
     * @param list<string> $directories The list of the directories
     * @param list<string> $ns          A list of namespace for which we should find the subset
     *
     * @return list<NamespaceInformation>
     */
    public function getDependenciesForNamespace(array $directories, array $ns): array
    {
        return $this->getFactory()
            ->createDependenciesForNamespace()
            ->getDependenciesForNamespace($directories, $ns);
    }

    /**
     * The error for a `(:require ...)` that matched no source file, or null
     * when it still resolves: already loaded, or a `phel.*` namespace (or the
     * target of a `clojure.*` remap) that Phel or an installed package ships.
     * The emitted `ns` form calls it on its miss path and throws the result,
     * located on the namespace in `$requiringFile` when that file is readable.
     *
     * @param list<string> $searchedDirectories
     */
    public function unresolvedRequireError(
        string $requiredNs,
        string $requiringNs,
        string $requiringFile = '',
        array $searchedDirectories = [],
    ): ?RuntimeException {
        return $this->getFactory()
            ->createUnresolvedRequireError()
            ->for($requiredNs, $requiringNs, $requiringFile, $searchedDirectories);
    }

    /**
     * Compiles a phel file and saves it to the give destination.
     */
    public function compileFile(string $src, string $dest): CompiledFile
    {
        return $this->getFactory()
            ->createFileCompiler()
            ->compileFile($src, $dest, true);
    }

    /**
     * Same as `compileFile`. However, the generated code is not written to a destination.
     */
    public function evalFile(string $src): CompiledFile
    {
        return $this->getFactory()
            ->createFileEvaluator()
            ->evalFile($src);
    }

    /**
     * Nothing waits to be written: each compiled file is on disk at once. For
     * hosts that call it.
     */
    public function flushCompiledCodeCache(): void {}

    /**
     * @return list<CompiledFile>
     */
    public function compileProject(BuildOptions $options): array
    {
        return $this->getFactory()
            ->createProjectCompiler()
            ->compileProject($options);
    }

    public function writeLocatedException(OutputInterface $output, CompilerException $e): void
    {
        $this->getFactory()
            ->getCommandFacade()
            ->writeLocatedException(
                $output,
                $e->getNestedException(),
                $e->getCodeSnippet(),
            );
    }

    public function writeStackTrace(OutputInterface $output, Throwable $e): void
    {
        $this->getFactory()
            ->getCommandFacade()
            ->writeStackTrace($output, $e);
    }

    /**
     * @return list<string> List of cleared paths
     */
    public function clearCache(): array
    {
        return $this->getFactory()
            ->createCacheClearer()
            ->clearAll();
    }

    public function getHealthCheck(): ModuleHealthCheckInterface
    {
        return $this->getFactory()->createBuildHealthCheck();
    }

    public function getOutputDirectory(): string
    {
        return $this->getFactory()
            ->getCommandFacade()
            ->getOutputDirectory();
    }

    private static function setLoadingDependencies(bool $isLoading): void
    {
        Registry::getInstance()->addDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::LOADING_DEPENDENCIES,
            $isLoading,
            // Public, it would be listed with the functions of `phel.core`.
            static fn(): PersistentMapInterface => Phel::map(Keyword::create('private'), true),
        );
    }
}

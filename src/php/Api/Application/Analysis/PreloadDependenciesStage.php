<?php

declare(strict_types=1);

namespace Phel\Api\Application\Analysis;

use Phel\Api\Application\NamespaceFormReader;
use Phel\Api\Domain\AnalysisStageInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\StandardError;
use Throwable;

use function array_map;
use function array_unique;
use function array_values;
use function dirname;
use function file_get_contents;
use function is_dir;
use function is_file;
use function realpath;

/**
 * Pre-load phel core and the project namespaces required (transitively) by
 * the file under analysis. Without this the analyzer reports false positives
 * (`PHEL001 Cannot resolve symbol`) for any aliased reference into a project
 * namespace, e.g. `c/step` where `(:require phelgeon\core :as c)`.
 *
 * Best-effort: any failure leaves the global env partially populated and
 * lets the following stages run, so legitimate diagnostics still surface.
 * What the loaded namespaces print goes to stderr: stdout carries the
 * diagnostics of `analyze`, `lint` and the `api-daemon` and LSP protocols.
 *
 * @internal
 */
final readonly class PreloadDependenciesStage implements AnalysisStageInterface
{
    public function __construct(
        private RunFacadeInterface $runFacade,
        private CompilerFacadeInterface $compilerFacade,
        private NamespaceFormReader $namespaceForm = new NamespaceFormReader(),
    ) {}

    public function run(string $source, string $uri, array &$context): array
    {
        StandardError::redirectEcho(fn() => $this->preload($source, $uri));

        return [];
    }

    private function preload(string $source, string $uri): void
    {
        try {
            $this->runFacade->loadPhelNamespaces();
        } catch (Throwable) {
            return;
        }

        if ($uri === '') {
            return;
        }

        $namespace = $this->savedNamespace($uri);
        $isSavedSource = $namespace !== null && file_get_contents($uri) === $source;
        foreach ($this->dependencies($uri, [...($namespace === null ? [] : [$namespace]), ...$this->requiredIn($source, $uri)]) as $dep) {
            if ($dep->getNamespace() === $namespace && (!$isSavedSource || $dep->getFile() === realpath($uri))) {
                continue;
            }

            try {
                $this->runFacade->evalFile($dep);
            } catch (Throwable) {
                // Skip a single bad dep so the rest can still load.
            }
        }
    }

    private function savedNamespace(string $uri): ?string
    {
        try {
            return is_file($uri) ? $this->runFacade->getNamespaceFromFile($uri)->getNamespace() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * What the `ns` form of the given text requires. An editor sends text that
     * is not on disk yet.
     *
     * @return list<string>
     */
    private function requiredIn(string $source, string $uri): array
    {
        try {
            foreach ($this->compilerFacade->readFormsBestEffort($source, $uri) as $form) {
                return array_values(array_unique(array_map(
                    Munge::canonicalNs(...),
                    $this->namespaceForm->requires($form)['aliases'],
                )));
            }
        } catch (Throwable) {
            // The next stage reports why the text does not read.
        }

        return [];
    }

    /**
     * One namespace at a time, so that a missing one does not hide the rest.
     *
     * @param list<string> $namespaces
     *
     * @return array<string, NamespaceInformation> by file
     */
    private function dependencies(string $uri, array $namespaces): array
    {
        $directories = [
            ...(is_dir(dirname($uri)) ? [dirname($uri)] : []),
            ...$this->runFacade->getAllPhelDirectories(),
        ];

        $dependencies = [];
        foreach ($namespaces as $namespace) {
            try {
                foreach ($this->runFacade->getDependenciesForNamespace($directories, [$namespace]) as $dep) {
                    $dependencies[$dep->getFile()] ??= $dep;
                }
            } catch (Throwable) {
                // The analyzer reports it.
            }
        }

        return $dependencies;
    }
}

<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\Extractor\NamespaceSorterInterface;
use Phel\Build\Domain\Extractor\TopologicalNamespaceSorter;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;

use SplQueue;

use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_replace;
use function array_slice;
use function array_values;
use function getcwd;
use function in_array;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 */
final readonly class DependenciesForNamespace
{
    public function __construct(
        private NamespaceExtractorInterface $namespaceExtractor,
        private BundledNamespaceIndex $bundledNamespaces,
        private MissingRequireReporter $missingRequireReporter,
        private CommandFacadeInterface $commandFacade,
        private NamespaceSorterInterface $sorter = new TopologicalNamespaceSorter(),
    ) {}

    /**
     * @param list<string> $directories
     * @param list<string> $ns
     *
     * @return list<NamespaceInformation>
     */
    public function getDependenciesForNamespace(array $directories, array $ns): array
    {
        // Seeds, index keys and declared dependencies are all matched as
        // strings, so both namespace separators have to collapse onto one
        // form first. A caller handing over the legacy backslash form
        // (`app\main`) otherwise matches nothing and gets an empty result with
        // no error; `Watch`'s file-change resolver produces exactly that form.
        $ns = array_map(Munge::canonicalNs(...), $ns);

        $workingDirectory = getcwd();
        if ($directories === [] || array_last($directories) !== $workingDirectory) {
            return $this->find($this->namespaceExtractor->getNamespacesFromDirectories($directories), $directories, $ns);
        }

        // A prompt adds the working directory last, for loose files in it. It
        // can be a home directory, or hold other projects with a library of
        // their own, so it is read only for what is nowhere else, unless the
        // project has its sources there.
        $configured = in_array($workingDirectory, $this->commandFacade->getAllPhelDirectories(), true)
            ? $directories
            : array_slice($directories, 0, -1);
        $found = $this->findAll($this->namespaceExtractor->getNamespacesFromDirectories($configured), $configured, $ns)
            ?? $this->findAll($this->scanWithLooseFiles($directories, $configured), $directories, $ns);

        if ($found !== null) {
            return $found;
        }

        // A prompt also asks for a file that was just written.
        if ($this->namespaceExtractor instanceof CachedNamespaceExtractor) {
            $this->namespaceExtractor->resetDirectoryScans();
        }

        return $this->find($this->scanWithLooseFiles($directories, $configured), $directories, $ns);
    }

    /**
     * Null when a namespace, or one that it requires, is missing.
     *
     * @param list<NamespaceInformation> $namespaceInformation
     * @param list<string>               $directories
     * @param list<string>               $ns
     *
     * @return list<NamespaceInformation>|null
     */
    private function findAll(array $namespaceInformation, array $directories, array $ns): ?array
    {
        try {
            $found = $this->find($namespaceInformation, $directories, $ns);
        } catch (CompilerException|ExtractorException) {
            return null;
        }

        $index = $this->indexPrimaries($found);
        $isFound = static fn(string $seed): bool => isset($index[$seed])
            || isset($index[FrameworkNamespaces::clojureTarget($seed) ?? '']);

        return array_all($ns, $isFound) ? $found : null;
    }

    /**
     * A loose file does not replace one of the configured directories.
     *
     * @param list<string> $directories
     * @param list<string> $configured
     *
     * @return list<NamespaceInformation>
     */
    private function scanWithLooseFiles(array $directories, array $configured): array
    {
        $all = $this->namespaceExtractor->getNamespacesFromDirectories($directories);
        $index = $this->indexPrimaries($all);
        $replaced = array_filter(
            $this->indexPrimaries($this->namespaceExtractor->getNamespacesFromDirectories($configured)),
            static fn(NamespaceInformation $info, string $namespace): bool => ($index[$namespace] ?? null)?->getFile() !== $info->getFile(),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($replaced === []) {
            return $all;
        }

        $index = array_replace($index, $replaced);
        $dependencies = array_map(
            static fn(NamespaceInformation $info): array => array_map(Munge::canonicalNs(...), $info->getDependencies()),
            $index,
        );

        // The sorter also returns the names of dependencies without a file.
        return array_values(array_filter(array_map(
            static fn(string $namespace): ?NamespaceInformation => $index[$namespace] ?? null,
            $this->sorter->sort(array_keys($index), $dependencies),
        )));
    }

    /**
     * Without the parts of a namespace, which start with `(in-ns ...)`: they
     * declare no requires, and its primary file takes them in with `(load ...)`.
     *
     * @param list<NamespaceInformation> $namespaceInformation
     *
     * @return array<string, NamespaceInformation>
     */
    private function indexPrimaries(array $namespaceInformation): array
    {
        $index = [];
        foreach ($namespaceInformation as $info) {
            if ($info->isPrimaryDefinition()) {
                $index[Munge::canonicalNs($info->getNamespace())] = $info;
            }
        }

        return $index;
    }

    /**
     * @param list<NamespaceInformation> $namespaceInformation dependencies first
     * @param list<string>               $directories          where they are from
     * @param list<string>               $ns
     *
     * @return list<NamespaceInformation>
     */
    private function find(array $namespaceInformation, array $directories, array $ns): array
    {
        $index = $this->indexPrimaries($namespaceInformation);
        /** @var SplQueue<string> $queue */
        $queue = new SplQueue();
        foreach (array_keys($index) as $namespace) {
            if (in_array($namespace, $ns, true)) {
                $queue->enqueue($namespace);
            }
        }

        // A `clojure.*` seed stands for its `phel.*` target, as a declared
        // dependency does; the emitted `ns` form hands one over as is.
        foreach ($ns as $seed) {
            $target = FrameworkNamespaces::clojureTarget($seed);
            if ($target !== null && !isset($index[$seed]) && isset($index[$target])) {
                $queue->enqueue($target);
            }
        }

        $requiredNamespaces = [];
        while (!$queue->isEmpty()) {
            $currentNs = $queue->dequeue();
            if (!array_key_exists($currentNs, $requiredNamespaces)
                && array_key_exists($currentNs, $index)
            ) {
                foreach ($index[$currentNs]->getDependencies() as $depNs) {
                    $queue->enqueue($this->resolveDependency($depNs, $currentNs, $index, $directories));
                }
            }

            $requiredNamespaces[$currentNs] = true;
        }

        return array_values(array_intersect_key($index, $requiredNamespaces));
    }

    /**
     * Resolves a declared dependency of `$requiringNs` to the namespace the walk
     * should enqueue, throwing when it points at nothing loadable. Such a
     * dependency was previously enqueued and then silently dropped, so a
     * typo'd or absent `(:require ...)` exited 0 with no feedback.
     *
     * @param array<string, NamespaceInformation> $index
     * @param list<string>                        $directories
     */
    private function resolveDependency(string $depNs, string $requiringNs, array $index, array $directories): string
    {
        $depNs = Munge::canonicalNs($depNs);

        if (array_key_exists($depNs, $index)) {
            return $depNs;
        }

        $target = FrameworkNamespaces::clojureTarget($depNs);
        if ($target !== null && array_key_exists($target, $index)) {
            return $target;
        }

        if ($this->bundledNamespaces->resolvesWithoutSource($depNs)) {
            return $target ?? $depNs;
        }

        throw $this->missingRequireReporter->error(
            $this->bundledNamespaces->missingNamespaceMessage($depNs, $requiringNs, array_keys($index)),
            $depNs,
            $index[$requiringNs]->getFile(),
            $directories,
        );
    }
}

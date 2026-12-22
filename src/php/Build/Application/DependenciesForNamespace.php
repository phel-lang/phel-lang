<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\Extractor\SourcePrecedence;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\MissingNsFormException;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use RuntimeException;

use function array_all;
use function array_any;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function getcwd;
use function in_array;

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
        private LooseFiles $looseFiles,
        private NamedFileError $namedFileError,
        private SourcePrecedence $precedence = new SourcePrecedence(),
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

        // A prompt adds the working directory last, for loose files in it. It
        // can be a home directory, or hold other projects with a library of
        // their own. So it is read only for a file that has another name than
        // its namespace, unless the project has its sources there.
        $workingDirectory = getcwd();
        $isPrompt = $directories !== [] && array_last($directories) === $workingDirectory;
        $configured = !$isPrompt || in_array($workingDirectory, $this->commandFacade->getAllPhelDirectories(), true)
            ? $directories
            : array_slice($directories, 0, -1);

        $found = $this->findOutsideGuessed($configured, $ns);
        if ($found !== null) {
            return $found;
        }

        if (!$isPrompt) {
            return $this->find($this->namespaceExtractor->getNamespacesFromDirectories($directories), $directories, $ns);
        }

        $found = $this->findAll($this->namespaceExtractor->getNamespacesFromDirectories($configured), $configured, $ns)
            ?? $this->findAll($this->addLooseFiles($workingDirectory, $configured, $ns), $directories, $ns)
            ?? $this->findAll($this->namespaceExtractor->getNamespacesFromDirectories($directories), $directories, $ns);

        if ($found !== null) {
            return $found;
        }

        // A prompt also asks for a file that was just written.
        if ($this->namespaceExtractor instanceof CachedNamespaceExtractor) {
            $this->namespaceExtractor->resetDirectoryScans();
        }

        return $this->find($this->namespaceExtractor->getNamespacesFromDirectories($directories), $directories, $ns);
    }

    /**
     * Throws when the namespace needs one that is not there.
     *
     * @param list<NamespaceInformation> $namespaceInformation
     * @param list<string>               $directories          where they are from
     */
    public function assertComplete(array $namespaceInformation, array $directories, string $namespace): void
    {
        if ($this->find($namespaceInformation, $directories, [Munge::canonicalNs($namespace)]) === []) {
            $error = $this->namedFileError->find($namespace, $directories);
            if ($error instanceof RuntimeException) {
                throw $error;
            }
        }
    }

    /**
     * A one-liner seldom needs a file of a guessed directory, which can be large.
     *
     * @param list<string> $directories
     * @param list<string> $ns
     *
     * @return list<NamespaceInformation>|null null also when such a file replaces one of these namespaces
     */
    private function findOutsideGuessed(array $directories, array $ns): ?array
    {
        if (!$this->precedence->hasGuessedDirectories()) {
            return null;
        }

        $directories = $this->precedence->withoutGuessed($directories);
        $found = $this->findAll($this->namespaceExtractor->getNamespacesFromDirectories($directories), $directories, $ns);
        if ($found === null) {
            return null;
        }

        $names = [...$ns, ...array_map(static fn(NamespaceInformation $info): string => $info->getNamespace(), $found)];

        return array_any($names, $this->precedence->isReplaced(...)) ? null : $found;
    }

    /**
     * @param list<string> $configured
     * @param list<string> $ns
     *
     * @return list<NamespaceInformation>
     */
    private function addLooseFiles(string $workingDirectory, array $configured, array $ns): array
    {
        $known = $this->indexPrimaries($this->namespaceExtractor->getNamespacesFromDirectories($configured));

        return array_values($this->looseFiles->addTo($known, $workingDirectory, $ns));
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
        } catch (AnalyzerException|CompilerException|ExtractorException|MissingNsFormException) {
            return null;
        }

        $index = $this->indexPrimaries($found);
        $isFound = static fn(string $seed): bool => isset($index[$seed])
            || isset($index[FrameworkNamespaces::clojureTarget($seed) ?? '']);

        return array_all($ns, $isFound) ? $found : null;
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
        // The library first: a project file can name a loaded module in full,
        // without requiring it, and `phel test` asks for those.
        $library = array_filter($ns, FrameworkNamespaces::isPhel(...));
        $found = [];
        foreach ([...$library, ...$ns] as $seed) {
            // A `clojure.*` seed stands for its `phel.*` target, as a declared
            // dependency does; the emitted `ns` form hands one over as is.
            $namespace = isset($index[$seed]) ? $seed : FrameworkNamespaces::clojureTarget($seed) ?? $seed;
            $this->collect($namespace, $index, $directories, $found);
        }

        return array_values(array_filter($found));
    }

    /**
     * Appends the namespace after all that it requires, in the listed order.
     *
     * @param array<string, NamespaceInformation>      $index
     * @param list<string>                             $directories
     * @param array<string, NamespaceInformation|null> $found       null while the walk is in it
     */
    private function collect(string $namespace, array $index, array $directories, array &$found): void
    {
        if (!isset($index[$namespace]) || array_key_exists($namespace, $found)) {
            return;
        }

        $found[$namespace] = null;
        foreach ($index[$namespace]->getDependencies() as $required) {
            $this->collect($this->resolveDependency($required, $namespace, $index, $directories), $index, $directories, $found);
        }

        unset($found[$namespace]);
        $found[$namespace] = $index[$namespace];
    }

    /**
     * Resolves a declared dependency of `$requiringNs` to the namespace the walk
     * goes on with, throwing when it points at nothing loadable. A typo'd or
     * absent `(:require ...)` would exit 0 with no feedback otherwise.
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

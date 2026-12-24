<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Runner;

use Phel\Run\Domain\Test\CannotFindAnyTestsException;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\PathContainment;

use function array_fill_keys;
use function array_find;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_pop;
use function array_push;
use function array_unique;
use function array_values;
use function file_get_contents;
use function is_dir;
use function is_file;
use function realpath;
use function str_starts_with;

/**
 * @internal
 */
final readonly class NamespaceCollector
{
    /** What `phel test`, its workers and `phel mutate` call around the test files. */
    public const array TEST_RUNNER_MODULES = ['phel.test', 'phel.json'];

    /** Its functions load and compile code by name, such as `require` and `reload!`. */
    private const string REPL_MODULE = 'phel.repl';

    public function __construct(
        private BuildFacadeInterface $buildFacade,
        private CommandFacadeInterface $commandFacade,
        private PathContainment $paths = new PathContainment(),
    ) {}

    /**
     * Whether a source, test or vendor directory defines this namespace.
     */
    public function exists(string $namespace): bool
    {
        $deps = $this->buildFacade->getDependenciesForNamespace(
            $this->commandFacade->getAllPhelDirectories(),
            [$namespace],
        );

        return array_any($deps, static fn(NamespaceInformation $info): bool => $info->getNamespace() === $namespace);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $runnerModules `phel.*` modules the caller runs the files with
     *
     * @return list<NamespaceInformation>
     */
    public function getDependenciesFromPaths(array $paths, array $runnerModules = self::TEST_RUNNER_MODULES): array
    {
        $allDirs = [
            ...$this->commandFacade->getSourceDirectories(),
            ...$this->commandFacade->getTestDirectories(),
            ...$this->commandFacade->getVendorSourceDirectories(),
        ];

        // One scan covers user test ns discovery, bundled phel.* discovery,
        // and the dependency walk that follows. Per-call directory caches in
        // the namespace extractor turn the three downstream consumers into a
        // single filesystem traversal.
        $allInfos = $this->buildFacade->getNamespaceFromDirectories($allDirs);

        $pathInfos = $this->resolvePathInfos($paths, $allInfos);
        $userNamespaces = $paths !== [] && $pathInfos === [] ? [] : $this->resolveUserNamespaces($pathInfos);
        if ($userNamespaces === []) {
            throw CannotFindAnyTestsException::inPaths($paths);
        }

        // An explicit path may live outside every configured directory. The
        // walk indexes only those directories, so it can neither find such a
        // file nor follow what it requires: seeding its namespace alone
        // dequeued a name with no index entry and dropped its dependencies on
        // the floor. Seeding the dependencies it declares makes the walk load
        // them in order, and the file itself is appended after them (#3187).
        $seeds = array_values(array_unique([
            ...$userNamespaces,
            ...$this->declaredDependencies($pathInfos),
            ...$this->reachableModules($allInfos, $pathInfos, [
                CompilerConstants::PHEL_CORE_NAMESPACE,
                ...$runnerModules,
                ...$userNamespaces,
            ]),
        ]));

        $dependencies = $this->buildFacade->getDependenciesForNamespace($allDirs, $seeds);

        return $this->appendUnresolvedPathInfos($pathInfos, $dependencies);
    }

    /**
     * The bundled `phel.*` modules the run can reach from `$roots`: through a
     * `(:require ...)`, or by name without one. Loading only these keeps a cold
     * run from compiling the whole library for a project that uses little of it.
     *
     * A module left out breaks the run: its name does not resolve, or reads as
     * null when the file that uses it comes from the cache. So a project file
     * that loads code nobody can read beforehand gets all of them.
     *
     * @param list<NamespaceInformation> $allInfos
     * @param list<NamespaceInformation> $pathInfos
     * @param list<string>               $roots
     *
     * @return list<string>
     */
    private function reachableModules(array $allInfos, array $pathInfos, array $roots): array
    {
        $bundled = array_fill_keys($this->bundledNamespaces($allInfos), true);

        // A namespace can span several files: each `(in-ns ...)` one counts.
        $files = [];
        $scanned = [];
        foreach ($allInfos as $info) {
            $files[$info->getNamespace()][$info->getFile()] = $info->getDependencies();
            $scanned[$info->getFile()] = true;
        }

        foreach ($pathInfos as $info) {
            $files[$info->getNamespace()][$info->getFile()] = $info->getDependencies();
        }

        $reached = [];
        $pending = $roots;
        while ($pending !== []) {
            $ns = array_pop($pending);
            if (isset($reached[$ns])) {
                continue;
            }

            if ($ns === self::REPL_MODULE) {
                return array_keys($bundled);
            }

            $reached[$ns] = true;
            foreach ($files[$ns] ?? [] as $file => $dependencies) {
                foreach ($dependencies as $dependency) {
                    // Both: a project can have a `clojure.*` namespace of its own.
                    $pending[] = $dependency;
                    $pending[] = FrameworkNamespaces::clojureTarget($dependency) ?? $dependency;
                }

                $source = (string) @file_get_contents($file);
                if (isset($bundled[$ns])) {
                    array_push($pending, ...ModuleReferences::calledIn($source));
                    continue;
                }

                if (ModuleReferences::loadsUnseenCode($source, isset($scanned[$file]))) {
                    return array_keys($bundled);
                }

                array_push($pending, ...ModuleReferences::mentionedIn($source));
            }
        }

        return array_keys(array_intersect_key($bundled, $reached));
    }

    /**
     * Every bundled `phel.*` namespace the scan found under a source or vendor
     * root.
     *
     * @param list<NamespaceInformation> $allInfos
     *
     * @return list<string>
     */
    private function bundledNamespaces(array $allInfos): array
    {
        $bundledRoots = $this->resolveRoots([
            ...$this->commandFacade->getSourceDirectories(),
            ...$this->commandFacade->getVendorSourceDirectories(),
        ]);

        $bundled = [];
        foreach ($allInfos as $info) {
            $ns = $info->getNamespace();
            if (!str_starts_with($ns, 'phel.')) {
                continue;
            }

            if (!$this->isFileUnderAny($info->getFile(), $bundledRoots)) {
                continue;
            }

            $bundled[$ns] = true;
        }

        return array_keys($bundled);
    }

    /**
     * The namespace information of every explicit path, read once and shared
     * by the seeding, the dependency seeding and the final append.
     *
     * A path is a file, a directory with files or the name of a namespace.
     *
     * @param list<string>               $paths
     * @param list<NamespaceInformation> $allInfos
     *
     * @return list<NamespaceInformation>
     */
    private function resolvePathInfos(array $paths, array $allInfos): array
    {
        $infos = [];
        foreach ($paths as $path) {
            if (is_dir($path)) {
                $root = realpath($path);
                foreach ($this->buildFacade->getNamespaceFromDirectories([$path], failOnInvalidNsForm: true) as $info) {
                    if ($root !== false && $this->paths->isUnder($info->getFile(), $root)) {
                        $infos[$info->getFile()] = $info;
                    }
                }

                continue;
            }

            $named = is_file($path) ? null : array_find(
                $allInfos,
                static fn(NamespaceInformation $info): bool => $info->isPrimaryDefinition() && $info->getNamespace() === Munge::canonicalNs($path),
            );
            $info = $named ?? $this->buildFacade->getNamespaceFromFile($path);
            $infos[$info->getFile()] = $info;
        }

        return array_values($infos);
    }

    /**
     * What the explicit paths `(:require ...)`, so the walk resolves and
     * orders them even when the requiring file is not under any configured
     * directory. Bundled `phel.*` requires resolve through the same walk.
     *
     * @param list<NamespaceInformation> $pathInfos
     *
     * @return list<string>
     */
    private function declaredDependencies(array $pathInfos): array
    {
        $dependencies = [];
        foreach ($pathInfos as $info) {
            foreach ($info->getDependencies() as $dependency) {
                $dependencies[] = $dependency;
            }
        }

        return $dependencies;
    }

    /**
     * Explicit paths may live outside every configured directory. The
     * dependency walk can only map namespaces back to files inside those
     * directories, so such files would be silently dropped from the run.
     * Append their own namespace information after everything they depend
     * on, which the walk has already placed via the seeds.
     *
     * @param list<NamespaceInformation> $pathInfos
     * @param list<NamespaceInformation> $dependencies
     *
     * @return list<NamespaceInformation>
     */
    private function appendUnresolvedPathInfos(array $pathInfos, array $dependencies): array
    {
        $resolved = [];
        foreach ($dependencies as $info) {
            $resolved[$info->getNamespace()] = true;
        }

        foreach ($pathInfos as $info) {
            if (isset($resolved[$info->getNamespace()])) {
                continue;
            }

            $dependencies[] = $info;
            $resolved[$info->getNamespace()] = true;
        }

        return $dependencies;
    }

    /**
     * Without explicit paths, every test file runs. Their scan is strict: a
     * test file whose `ns` form does not compile fails the run with its error,
     * where the lenient scan of every directory skips it and the run passed
     * without its tests (#3992).
     *
     * @param list<NamespaceInformation> $pathInfos
     *
     * @return list<string>
     */
    private function resolveUserNamespaces(array $pathInfos): array
    {
        if ($pathInfos !== []) {
            return array_map(
                static fn(NamespaceInformation $info): string => $info->getNamespace(),
                $pathInfos,
            );
        }

        $testDirectories = $this->commandFacade->getTestDirectories();
        $testRoots = $this->resolveRoots($testDirectories);

        $namespaces = [];
        foreach ($this->buildFacade->getNamespaceFromDirectories($testDirectories, failOnInvalidNsForm: true) as $info) {
            if ($this->isFileUnderAny($info->getFile(), $testRoots)) {
                $namespaces[$info->getNamespace()] = true;
            }
        }

        return array_keys($namespaces);
    }

    /**
     * @param list<string> $directories
     *
     * @return list<string>
     */
    private function resolveRoots(array $directories): array
    {
        $roots = [];
        foreach ($directories as $dir) {
            $real = realpath($dir);
            $roots[] = $real !== false ? $real : $dir;
        }

        return $roots;
    }

    /**
     * @param list<string> $roots
     */
    private function isFileUnderAny(string $file, array $roots): bool
    {
        return array_any($roots, fn(string $root): bool => $this->paths->isUnder($file, $root));
    }
}

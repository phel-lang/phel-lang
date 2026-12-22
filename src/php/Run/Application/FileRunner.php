<?php

declare(strict_types=1);

namespace Phel\Run\Application;

use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Lang\LoadClasspath;
use Phel\Lang\Registry;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceFileNames;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\PathContainment;

use function array_any;
use function array_diff;
use function array_find;
use function array_unique;
use function array_values;
use function dirname;
use function is_file;
use function realpath;
use function stat;
use function str_replace;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 */
final readonly class FileRunner
{
    private const string PHEL_PREFIX = 'phel.';

    private const string CLOJURE_PREFIX = 'clojure.';

    public function __construct(
        private BuildFacadeInterface $buildFacade,
        private CommandFacadeInterface $commandFacade,
        private BundledNamespaceDetector $bundledNamespaceDetector,
        private PathContainment $paths = new PathContainment(),
    ) {}

    public function run(string $filename): void
    {
        $scriptInfo = $this->buildFacade->getNamespaceFromFile($filename);
        $scriptDir = dirname($filename);

        $primaryDirs = [
            ...$this->commandFacade->getSourceDirectories(),
            ...$this->commandFacade->getVendorSourceDirectories(),
        ];

        LoadClasspath::publish([...$primaryDirs, $scriptDir]);
        new DataReadersLoader($this->buildFacade)->load($primaryDirs);

        $namespace = $scriptInfo->getNamespace();
        $seeds = $this->primarySeeds($scriptInfo, $filename);
        $isOnItsOwn = $this->isOnItsOwn($scriptInfo, $primaryDirs);
        if ($isOnItsOwn) {
            $seeds = array_values(array_diff($seeds, [$namespace]));
        }

        $primaryInfos = $this->buildFacade->getDependenciesForNamespace($primaryDirs, $seeds);

        $resolved = $this->indexByNamespace($primaryInfos);
        $files = !$isOnItsOwn && isset($resolved[$namespace])
            ? $primaryInfos
            : [...$primaryInfos, ...$this->resolveAdHocFallback($scriptInfo, $scriptDir, $resolved), $scriptInfo];

        foreach ($files as $file) {
            $this->buildFacade->evalFile($file->getFile());
        }
    }

    /**
     * Whether the script runs as the named file, and not as the one that has its
     * namespace in the source directories: it is outside of them, or another file
     * there has its namespace. A part, which starts with `in-ns`, runs with the
     * file that has its namespace.
     *
     * @param list<string> $primaryDirs
     */
    private function isOnItsOwn(NamespaceInformation $scriptInfo, array $primaryDirs): bool
    {
        if (!$scriptInfo->isPrimaryDefinition()) {
            return false;
        }

        // Not to read a source directory for nothing. In lower case, because a
        // path can be typed in another one.
        $file = strtolower($scriptInfo->getFile());
        if (!array_any($primaryDirs, fn(string $directory): bool => $this->paths->isUnder($file, strtolower($directory)))) {
            return true;
        }

        $own = array_find(
            $this->buildFacade->getNamespaceFromDirectories($primaryDirs),
            static fn(NamespaceInformation $info): bool => $info->isPrimaryDefinition()
                && $info->getNamespace() === $scriptInfo->getNamespace(),
        );

        return $own !== null && !$this->isSameFile($own->getFile(), $scriptInfo->getFile());
    }

    /**
     * Not by path alone: `realpath()` keeps the case in which it was typed.
     */
    private function isSameFile(string $file, string $other): bool
    {
        if (realpath($file) === realpath($other)) {
            return true;
        }

        $stat = @stat($file);
        $otherStat = @stat($other);

        return $stat !== false && $otherStat !== false
            && $stat['ino'] > 0
            && $stat['ino'] === $otherStat['ino']
            && $stat['dev'] === $otherStat['dev'];
    }

    /**
     * Seeds the dependency walk. The union of four sources, in order:
     *
     * - the script's own namespace;
     * - {@see CompilerConstants::PHEL_CORE_NAMESPACE}, always present;
     * - bundled `phel.*` modules referenced via fully qualified form (so
     *   `phel.async/delay` resolves without an explicit require) plus
     *   Clojure-compatible requires remapped to their Phel equivalent
     *   (e.g. `clojure.test` -> `phel.test`);
     * - the script's own direct requires, kept because an ad-hoc script in
     *   `dirname` rather than a configured `srcDir` is not itself
     *   discoverable, so its transitive deps would otherwise be missed even
     *   when they live under `srcDirs`/vendor. Missing seeds are ignored by
     *   dependency resolution, so raw `clojure.*` deps are preserved.
     *
     * @return list<string>
     */
    private function primarySeeds(NamespaceInformation $scriptInfo, string $filename): array
    {
        $dependencies = $scriptInfo->getDependencies();

        return array_values(array_unique([
            $scriptInfo->getNamespace(),
            CompilerConstants::PHEL_CORE_NAMESPACE,
            ...$this->bundledNamespaceDetector->detect($filename),
            ...$this->bundledNamespaceDetector->remapClojureDependencies($dependencies),
            ...$dependencies,
        ]));
    }

    /**
     * @param list<NamespaceInformation> $infos
     *
     * @return array<string, NamespaceInformation>
     */
    private function indexByNamespace(array $infos): array
    {
        $indexed = [];
        foreach ($infos as $info) {
            $indexed[$info->getNamespace()] = $info;
        }

        return $indexed;
    }

    /**
     * Resolves the script's transitive `(:require ...)` chain by name-matching
     * against `$fallbackDir`. The script itself is excluded; the caller
     * evaluates it last so it lands in the user-visible namespace. Walking
     * the dependency graph this way avoids handing `dirname($filename)` to
     * the recursive extractor, which would emit duplicate-namespace warnings
     * for unrelated siblings sitting next to the script. DFS post-order
     * guarantees each dep is appended after its own deps, so multi-hop
     * ad-hoc chains (a -> b -> c) evaluate in dependency-first order.
     *
     * @param array<string, NamespaceInformation> $alreadyResolved
     *
     * @return list<NamespaceInformation>
     */
    private function resolveAdHocFallback(
        NamespaceInformation $scriptInfo,
        string $fallbackDir,
        array $alreadyResolved,
    ): array {
        $found = [];
        $seen = $alreadyResolved + [$scriptInfo->getNamespace() => true];

        foreach ($scriptInfo->getDependencies() as $dep) {
            $this->collectAdHocDep($dep, $fallbackDir, $seen, $found);
        }

        return $found;
    }

    /**
     * @param array<string, mixed>       $seen
     * @param list<NamespaceInformation> $found
     */
    private function collectAdHocDep(
        string $namespace,
        string $fallbackDir,
        array &$seen,
        array &$found,
    ): void {
        if (isset($seen[$namespace])) {
            return;
        }

        $seen[$namespace] = true;

        try {
            $info = $this->findSibling($fallbackDir, $namespace);
        } catch (ExtractorException $extractorException) {
            // A sibling file exists but cannot be read/parsed. Tolerate it
            // only when the namespace resolves some other way; otherwise the
            // script is broken and silently skipping the dependency would
            // just defer the failure to a confusing "not defined" later.
            if (!$this->isResolvableWithoutSibling($namespace)) {
                throw $extractorException;
            }

            return;
        }

        // Not a sibling of the script. A require that resolves nowhere fails
        // when the requiring file's `ns` form runs, which points at it in that
        // file; failing here could only name the two namespaces.
        if (!$info instanceof NamespaceInformation) {
            return;
        }

        foreach ($info->getDependencies() as $dep) {
            $this->collectAdHocDep($dep, $fallbackDir, $seen, $found);
        }

        $found[] = $info;
    }

    /**
     * Whether a sibling that fails to parse can be passed over because its
     * namespace resolves some other way: a framework-provided `phel.*`/
     * `clojure.*` namespace, or one already in the runtime registry.
     */
    private function isResolvableWithoutSibling(string $namespace): bool
    {
        $canonical = str_replace('\\', '.', $namespace);

        if (str_starts_with($canonical, self::PHEL_PREFIX)
            || str_starts_with($canonical, self::CLOJURE_PREFIX)
        ) {
            return true;
        }

        return Registry::getInstance()->hasNamespace(str_replace('-', '_', $canonical));
    }

    /**
     * The file below `$dir` that has the name of the namespace, and that
     * namespace in it.
     */
    private function findSibling(string $dir, string $namespace): ?NamespaceInformation
    {
        foreach (NamespaceFileNames::of($namespace) as $name) {
            $file = $dir . DIRECTORY_SEPARATOR . $name;
            $info = is_file($file) ? $this->buildFacade->getNamespaceFromFile($file) : null;
            if ($info?->getNamespace() === Munge::canonicalNs($namespace)) {
                return $info;
            }
        }

        return null;
    }
}

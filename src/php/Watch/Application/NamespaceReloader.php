<?php

declare(strict_types=1);

namespace Phel\Watch\Application;

use Phel;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\ReplConstants;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use Throwable;

use function array_all;
use function array_any;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_values;
use function hash_file;
use function is_file;

/**
 * Loads changed namespaces into the running process, in one pass over them
 * and all they require. A namespace runs only when everything it requires is
 * in memory: its `ns` form would load the rest, and fail with it.
 *
 * @internal
 */
final class NamespaceReloader
{
    /**
     * The namespaces in memory, with the hash of the source.
     *
     * @var array<string, string>
     */
    private array $loaded = [];

    /**
     * The hash of the last source that failed.
     *
     * @var array<string, string>
     */
    private array $failed = [];

    /**
     * Saved namespaces that are not loaded in that version yet: they failed,
     * or wait for one they require. Every save tries again.
     *
     * @var array<string, true>
     */
    private array $pending = [];

    public function __construct(
        private readonly RunFacadeInterface $runFacade,
        private readonly BuildFacadeInterface $buildFacade,
        private readonly ReloadEventPublisherInterface $publisher,
    ) {}

    /**
     * @param list<string> $namespaces that changed
     * @param list<string> $srcDirs
     *
     * @return list<string> what was loaded, in this order
     */
    public function reload(array $namespaces, array $srcDirs): array
    {
        // The scan of the source directories is kept for the whole process. A
        // file that is new, renamed or moved to another namespace is not in it.
        $this->buildFacade->refreshNamespaceScans();

        // A changed file defines the names of its earlier version again, which
        // only the interactive mode allows.
        $previous = Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE);
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        try {
            return $this->load(array_fill_keys(array_map(Munge::canonicalNs(...), $namespaces), true), $srcDirs);
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, $previous);
        }
    }

    /**
     * @param array<string, true> $changed
     * @param list<string>        $srcDirs
     *
     * @return list<string>
     */
    private function load(array $changed, array $srcDirs): array
    {
        $needed = $this->filesFor(array_keys($changed), $srcDirs, $this->publisher->publishFailure(...));
        // What these cannot find was reported when they were saved.
        $files = $needed + $this->filesFor(array_keys($this->pending), $srcDirs, static function (): void {});
        $this->pending += $changed;

        $reloaded = [];
        // Both look through the files that are up to date, at any depth.
        $isComplete = [];
        $isNew = [];
        foreach ($files as $namespace => $file) {
            $requires = array_map(Munge::canonicalNs(...), $file->getDependencies());
            $source = $this->sourceHash($file->getFile());
            $hasAllItRequires = array_all($requires, static fn(string $required): bool => $isComplete[$required] ?? true);
            $requiresNew = array_any($requires, static fn(string $required): bool => $isNew[$required] ?? false);

            // Loaded again without need, a namespace would lose its state. One
            // that failed runs again when there is a reason to expect more.
            $isDue = isset($changed[$namespace]) || (
                ($this->loaded[$namespace] ?? null) !== $source && (
                    isset($needed[$namespace])
                    || ($this->failed[$namespace] ?? null) !== $source
                    || $requiresNew
                )
            );

            if ($isDue && $hasAllItRequires && $this->run($file, $namespace, $source)) {
                $reloaded[$namespace] = $file->getNamespace();
            }

            $isComplete[$namespace] = $hasAllItRequires && isset($this->loaded[$namespace]);
            $isNew[$namespace] = $requiresNew || isset($reloaded[$namespace]);
        }

        return array_values($reloaded);
    }

    private function run(NamespaceInformation $file, string $namespace, string $source): bool
    {
        try {
            $this->runFacade->evalFile($file);
        } catch (Throwable $throwable) {
            $this->failed[$namespace] = $source;
            $this->publisher->publishFailure($throwable);

            return false;
        }

        $this->loaded[$namespace] = $source;
        unset($this->failed[$namespace], $this->pending[$namespace]);

        return true;
    }

    /**
     * The files of the namespaces and of all they require, in dependency order.
     * When one of them requires what does not exist, the others are still found.
     *
     * @param list<string>              $namespaces
     * @param list<string>              $srcDirs
     * @param callable(Throwable): void $onFailure
     *
     * @return array<string, NamespaceInformation>
     */
    private function filesFor(array $namespaces, array $srcDirs, callable $onFailure): array
    {
        try {
            return $this->byNamespace($this->buildFacade->getDependenciesForNamespace($srcDirs, $namespaces));
        } catch (Throwable) {
            $files = [];
            $failures = [];
            foreach ($namespaces as $namespace) {
                try {
                    $files += $this->byNamespace($this->buildFacade->getDependenciesForNamespace($srcDirs, [$namespace]));
                } catch (Throwable $throwable) {
                    $failures[$throwable->getMessage()] = $throwable;
                }
            }

            array_map($onFailure, array_values($failures));

            return $files;
        }
    }

    /**
     * @param list<NamespaceInformation> $files
     *
     * @return array<string, NamespaceInformation>
     */
    private function byNamespace(array $files): array
    {
        $byNamespace = [];
        foreach ($files as $file) {
            $byNamespace[Munge::canonicalNs($file->getNamespace())] = $file;
        }

        return $byNamespace;
    }

    /**
     * Not the modification time: it has whole seconds, and two versions of a
     * file outside the watched paths can be written within one.
     */
    private function sourceHash(string $file): string
    {
        return is_file($file) ? (string) hash_file('xxh128', $file) : '';
    }
}

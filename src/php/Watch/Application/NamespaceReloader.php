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

use function array_diff_key;
use function array_filter;
use function array_find;
use function array_flip;
use function array_keys;
use function array_map;
use function array_values;
use function hash_file;
use function in_array;
use function is_file;

/**
 * Loads changed namespaces into the running process. A namespace they require
 * is loaded only when the version on disk is not there yet: loading it again
 * would reset its state with every save.
 *
 * @internal
 */
final class NamespaceReloader
{
    /**
     * The namespaces loaded so far, with the hash of the source.
     *
     * @var array<string, string>
     */
    private array $loaded = [];

    /**
     * Namespaces that could not load yet, each with the required one that is
     * missing: one that never loaded. They load as soon as that one does.
     *
     * @var array<string, string>
     */
    private array $waiting = [];

    /**
     * Namespaces with a require that does not exist, their own or one behind
     * it. They load once all are found, such as after the file was created.
     *
     * @var array<string, true>
     */
    private array $unresolved = [];

    /**
     * Files that failed in this save. Several can require one, it runs once.
     *
     * @var array<string, true>
     */
    private array $failed = [];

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
        $this->failed = [];

        // A changed file defines the names of its earlier version again, which
        // only the interactive mode allows.
        $previous = Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE);
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        try {
            $reloaded = $this->load([...$namespaces, ...$this->takeResolved($srcDirs)], $srcDirs);
            // It ends, because each round needs a namespace that never loaded before.
            while (($ready = $this->takeReady()) !== []) {
                $reloaded = [...$reloaded, ...$this->load($ready, $srcDirs)];
            }

            return $reloaded;
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, $previous);
        }
    }

    /**
     * @param list<string> $srcDirs
     *
     * @return list<string> the namespaces of which every require exists by now
     */
    private function takeResolved(array $srcDirs): array
    {
        $resolved = [];
        foreach (array_keys($this->unresolved) as $namespace) {
            try {
                $this->buildFacade->getDependenciesForNamespace($srcDirs, [$namespace]);
            } catch (Throwable) {
                // Reported when it was saved.
                continue;
            }

            $resolved[] = $namespace;
        }

        $this->unresolved = array_diff_key($this->unresolved, array_flip($resolved));

        return $resolved;
    }

    /**
     * @return list<string> the namespaces that wait no longer
     */
    private function takeReady(): array
    {
        $ready = array_filter($this->waiting, fn(string $missing): bool => isset($this->loaded[$missing]));
        $this->waiting = array_diff_key($this->waiting, $ready);

        return array_keys($ready);
    }

    /**
     * A file that fails does not keep the others from loading, except those
     * that require it when no earlier version of it is in memory.
     *
     * @param list<string> $namespaces
     * @param list<string> $srcDirs
     *
     * @return list<string>
     */
    private function load(array $namespaces, array $srcDirs): array
    {
        $changed = array_map(Munge::canonicalNs(...), $namespaces);
        $reloaded = [];
        $missing = [];
        foreach ($this->filesFor($namespaces, $srcDirs) as $file) {
            $namespace = Munge::canonicalNs($file->getNamespace());
            $source = $this->sourceHash($file->getFile());
            $loaded = $this->loaded[$namespace] ?? null;
            if ($loaded === $source && !in_array($namespace, $changed, true)) {
                continue;
            }

            $waitsFor = array_find(
                array_map(Munge::canonicalNs(...), $file->getDependencies()),
                static fn(string $required): bool => in_array($required, $missing, true),
            );
            if ($waitsFor !== null) {
                $this->waiting[$namespace] = $waitsFor;
                if ($loaded === null) {
                    $missing[] = $namespace;
                }

                continue;
            }

            unset($this->waiting[$namespace]);
            if ($this->runs($file)) {
                $this->loaded[$namespace] = $source;
                $reloaded[] = $file->getNamespace();
            } elseif ($loaded === null) {
                $missing[] = $namespace;
            }
        }

        return $reloaded;
    }

    private function runs(NamespaceInformation $file): bool
    {
        if (isset($this->failed[$file->getNamespace()])) {
            return false;
        }

        try {
            $this->runFacade->evalFile($file);
        } catch (Throwable $throwable) {
            $this->failed[$file->getNamespace()] = true;
            $this->publisher->publishFailure($throwable);

            return false;
        }

        return true;
    }

    /**
     * The files of the namespaces and of all they require, in dependency order.
     * When one of them requires what does not exist, the others are still found.
     *
     * @param list<string> $namespaces
     * @param list<string> $srcDirs
     *
     * @return list<NamespaceInformation>
     */
    private function filesFor(array $namespaces, array $srcDirs): array
    {
        try {
            return $this->buildFacade->getDependenciesForNamespace($srcDirs, $namespaces);
        } catch (Throwable) {
            $files = [];
            $failures = [];
            foreach ($namespaces as $namespace) {
                try {
                    foreach ($this->buildFacade->getDependenciesForNamespace($srcDirs, [$namespace]) as $file) {
                        $files[$file->getNamespace()] ??= $file;
                    }
                } catch (Throwable $throwable) {
                    $this->unresolved[Munge::canonicalNs($namespace)] = true;
                    $failures[$throwable->getMessage()] = $throwable;
                }
            }

            foreach ($failures as $failure) {
                $this->publisher->publishFailure($failure);
            }

            return array_values($files);
        }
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

<?php

declare(strict_types=1);

namespace Phel\Watch\Application;

use Phel;
use Phel\Shared\CompileOptions;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\ReplConstants;
use Phel\Watch\Domain\NamespaceResolverInterface;
use Phel\Watch\Domain\ProjectReindexerInterface;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use Phel\Watch\Domain\ReloadOrchestratorInterface;
use Phel\Watch\Transfer\WatchEvent;
use Throwable;

use function array_intersect;
use function array_keys;
use function array_map;
use function hash_file;
use function in_array;
use function is_file;
use function sprintf;

/**
 * Given a batch of file-change events, figures out the affected namespaces,
 * reloads them in dependency order, re-runs the `:on-reload` tests in each,
 * publishes a reload event, and re-indexes the project for tooling.
 *
 * @internal
 */
final class ReloadOrchestrator implements ReloadOrchestratorInterface
{
    /**
     * The namespaces this watcher loaded, with the hash of the source.
     *
     * @var array<string, string>
     */
    private array $loaded = [];

    /**
     * Changed files that could not load yet, because one they require never
     * did. They come with the next batch, so fixing that one loads them, too.
     *
     * @var array<string, true>
     */
    private array $waiting = [];

    public function __construct(
        private readonly NamespaceResolverInterface $namespaceResolver,
        private readonly RunFacadeInterface $runFacade,
        private readonly BuildFacadeInterface $buildFacade,
        private readonly ProjectReindexerInterface $reindexer,
        private readonly ReloadEventPublisherInterface $publisher,
    ) {}

    /**
     * @param list<WatchEvent> $events
     * @param list<string>     $srcDirs
     *
     * @return list<string>
     */
    public function handleChanges(array $events, array $srcDirs): array
    {
        if ($events === []) {
            return [];
        }

        $namespaces = $this->resolveNamespaces($events);
        if ($namespaces === []) {
            $this->publisher->publish($events, []);
            return [];
        }

        $reloaded = $this->reloadNamespaces($namespaces, $srcDirs);
        $this->runReloadHooks($reloaded);
        $this->reindex($srcDirs);
        $this->publisher->publish($events, $reloaded);

        return $reloaded;
    }

    /**
     * @param list<WatchEvent> $events
     *
     * @return list<string>
     */
    private function resolveNamespaces(array $events): array
    {
        /** @var array<string, bool> $seen */
        $seen = [];
        $namespaces = [];

        foreach ($events as $event) {
            if ($event->kind === WatchEvent::KIND_DELETED) {
                continue;
            }

            $ns = $this->namespaceResolver->resolveFromFile($event->path);
            if ($ns === null) {
                continue;
            }

            if (isset($seen[$ns])) {
                continue;
            }

            $seen[$ns] = true;
            $namespaces[] = $ns;
        }

        return $namespaces;
    }

    /**
     * @param list<string> $namespaces
     * @param list<string> $srcDirs
     *
     * @return list<string>
     */
    private function reloadNamespaces(array $namespaces, array $srcDirs): array
    {
        // The scan of the source directories is kept for the whole process. A
        // file that is new, renamed or moved to another namespace is not in it.
        $this->buildFacade->refreshNamespaceScans();

        try {
            $files = $this->buildFacade->getDependenciesForNamespace($srcDirs, [...$namespaces, ...array_keys($this->waiting)]);
        } catch (Throwable $throwable) {
            $this->publisher->publishFailure($throwable);

            return [];
        }

        // A changed file defines the names of its earlier version again, which
        // only the interactive mode allows.
        $previous = Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE);
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        try {
            return $this->load($files, array_map(Munge::canonicalNs(...), $namespaces));
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, $previous);
        }
    }

    /**
     * Loads the changed files, and what they require unless this watcher has
     * loaded it already: its state would start over with every save. A file
     * that fails does not keep the others from loading, except those that
     * require it when there is no earlier version of it in memory.
     *
     * @param list<NamespaceInformation> $files   in dependency order
     * @param list<string>               $changed namespaces
     *
     * @return list<string>
     */
    private function load(array $files, array $changed): array
    {
        $reloaded = [];
        $missing = [];
        foreach ($files as $info) {
            $namespace = Munge::canonicalNs($info->getNamespace());
            $source = $this->sourceHash($info->getFile());
            $loaded = $this->loaded[$namespace] ?? null;
            if ($loaded === $source && !in_array($namespace, $changed, true)) {
                continue;
            }

            if (array_intersect(array_map(Munge::canonicalNs(...), $info->getDependencies()), $missing) !== []) {
                $missing[] = $namespace;
                $this->waiting[$namespace] = true;
                continue;
            }

            unset($this->waiting[$namespace]);

            try {
                $this->runFacade->evalFile($info);
            } catch (Throwable $throwable) {
                $this->publisher->publishFailure($throwable);
                if ($loaded === null) {
                    $missing[] = $namespace;
                }

                continue;
            }

            $this->loaded[$namespace] = $source;
            $reloaded[] = $info->getNamespace();
        }

        return $reloaded;
    }

    /**
     * Not the modification time: it has whole seconds, and two versions of a
     * file outside the watched paths can be written within one.
     */
    private function sourceHash(string $file): string
    {
        return is_file($file) ? (string) hash_file('xxh128', $file) : '';
    }

    /**
     * @param list<string> $reloadedNamespaces
     */
    private function runReloadHooks(array $reloadedNamespaces): void
    {
        // Without the namespace that registers them there are no hooks.
        if (!Phel::hasDefinition('phel.watch', 'run-on-reload-hooks')) {
            return;
        }

        foreach ($reloadedNamespaces as $namespace) {
            $code = sprintf('(phel.watch/run-on-reload-hooks "%s")', $namespace);
            try {
                $this->runFacade->eval($code, new CompileOptions());
            } catch (Throwable $throwable) {
                // Hooks are best-effort. Do not fail the watch loop.
                $this->publisher->publishFailure($throwable);
            }
        }
    }

    /**
     * @param list<string> $srcDirs
     */
    private function reindex(array $srcDirs): void
    {
        $this->reindexer->reindex($srcDirs);
    }
}

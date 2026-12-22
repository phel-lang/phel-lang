<?php

declare(strict_types=1);

namespace Phel\Watch\Application;

use Phel;
use Phel\Shared\CompileOptions;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\ReplConstants;
use Phel\Watch\Domain\NamespaceResolverInterface;
use Phel\Watch\Domain\ProjectReindexerInterface;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use Phel\Watch\Domain\ReloadOrchestratorInterface;
use Phel\Watch\Transfer\WatchEvent;
use Throwable;

use function sprintf;

/**
 * Given a batch of file-change events, figures out the affected namespaces,
 * reloads them in dependency order, re-runs the `:on-reload` tests in each,
 * publishes a reload event, and re-indexes the project for tooling.
 *
 * @internal
 */
final readonly class ReloadOrchestrator implements ReloadOrchestratorInterface
{
    public function __construct(
        private NamespaceResolverInterface $namespaceResolver,
        private RunFacadeInterface $runFacade,
        private BuildFacadeInterface $buildFacade,
        private ProjectReindexerInterface $reindexer,
        private ReloadEventPublisherInterface $publisher,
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
        try {
            $deps = $this->buildFacade->getDependenciesForNamespace($srcDirs, $namespaces);
        } catch (Throwable $throwable) {
            $this->publisher->publishFailure($throwable);

            return [];
        }

        $reloaded = [];
        foreach ($deps as $info) {
            try {
                $this->evalRedefining($info);
            } catch (Throwable $throwable) {
                // Keep going so one broken file doesn't prevent the rest of
                // the chain from reloading.
                $this->publisher->publishFailure($throwable);
                continue;
            }

            $reloaded[] = $info->getNamespace();
        }

        return $reloaded;
    }

    /**
     * A changed file defines the names of its earlier version again, which only
     * the interactive mode allows. It is set for each file, because `phel.core`
     * can be one of them, and loading it switches the mode off.
     */
    private function evalRedefining(NamespaceInformation $info): void
    {
        $previous = Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE);
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        try {
            $this->runFacade->evalFile($info);
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, $previous);
        }
    }

    /**
     * @param list<string> $reloadedNamespaces
     */
    private function runReloadHooks(array $reloadedNamespaces): void
    {
        foreach ($reloadedNamespaces as $namespace) {
            $code = sprintf('(phel.watch/run-on-reload-hooks "%s")', $namespace);
            try {
                $this->runFacade->structuredEval($code, new CompileOptions());
            } catch (Throwable) {
                // Hooks are best-effort. Do not fail the watch loop.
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

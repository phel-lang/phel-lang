<?php

declare(strict_types=1);

namespace PhelTest\Unit\Watch\Application;

use Gacela\Framework\Health\ModuleHealthCheckInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Shared\BuildOptions;
use Phel\Shared\CompiledFile;
use Phel\Shared\CompileOptions;
use Phel\Shared\Eval\EvalResult;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Watch\Application\NamespaceReloader;
use Phel\Watch\Application\NamespaceResolver;
use Phel\Watch\Application\ReloadOrchestrator;
use Phel\Watch\Domain\ProjectReindexerInterface;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use Phel\Watch\Transfer\WatchEvent;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class ReloadOrchestratorTest extends TestCase
{
    public function test_it_reloads_changed_namespace_and_dependencies_in_order(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'watch-ro-');
        self::assertNotFalse($file);

        try {
            file_put_contents($file, "(ns app\\core)\n");

            $infoA = new NamespaceInformation($file, 'app\\core', []);
            $infoB = new NamespaceInformation($file . '-b', 'app\\consumer', ['app\\core']);

            $build = new FakeBuildFacade([$infoA, $infoB]);
            $run = new FakeRunFacade();
            $reindexer = new FakeProjectReindexer();
            $publisher = new RecordingPublisher();

            $orchestrator = new ReloadOrchestrator(
                new NamespaceResolver(),
                new NamespaceReloader($run, $build, $publisher),
                $run,
                $reindexer,
                $publisher,
            );

            $reloaded = $orchestrator->handleChanges(
                [new WatchEvent($file, WatchEvent::KIND_MODIFIED)],
                ['/src'],
            );

            self::assertSame(['app\\core', 'app\\consumer'], $reloaded);
            self::assertSame(['app\\core', 'app\\consumer'], $publisher->lastNamespaces);
            self::assertSame(2, $run->evalFileCount);
            self::assertSame(1, $reindexer->count);
        } finally {
            @unlink($file);
        }
    }

    public function test_it_skips_deleted_files(): void
    {
        $build = new FakeBuildFacade([]);
        $run = new FakeRunFacade();
        $reindexer = new FakeProjectReindexer();
        $publisher = new RecordingPublisher();

        $orchestrator = new ReloadOrchestrator(
            new NamespaceResolver(),
            new NamespaceReloader($run, $build, $publisher),
            $run,
            $reindexer,
            $publisher,
        );

        $reloaded = $orchestrator->handleChanges(
            [new WatchEvent('/gone.phel', WatchEvent::KIND_DELETED)],
            ['/src'],
        );

        self::assertSame([], $reloaded);
        self::assertSame([], $publisher->lastNamespaces);
        self::assertSame(0, $run->evalFileCount);
        self::assertSame(0, $reindexer->count);
    }

    public function test_it_returns_empty_list_for_empty_event_batch(): void
    {
        $orchestrator = new ReloadOrchestrator(
            new NamespaceResolver(),
            new NamespaceReloader(new FakeRunFacade(), new FakeBuildFacade([]), new RecordingPublisher()),
            new FakeRunFacade(),
            new FakeProjectReindexer(),
            new RecordingPublisher(),
        );

        self::assertSame([], $orchestrator->handleChanges([], ['/src']));
    }

    public function test_it_publishes_event_when_no_namespaces_resolve(): void
    {
        $reindexer = new FakeProjectReindexer();
        $publisher = new RecordingPublisher();

        $orchestrator = new ReloadOrchestrator(
            new NamespaceResolver(),
            new NamespaceReloader(new FakeRunFacade(), new FakeBuildFacade([]), $publisher),
            new FakeRunFacade(),
            $reindexer,
            $publisher,
        );

        $result = $orchestrator->handleChanges(
            [new WatchEvent('/no-such.phel', WatchEvent::KIND_MODIFIED)],
            ['/src'],
        );

        self::assertSame([], $result);
        // Re-index must not run when nothing reloaded.
        self::assertSame(0, $reindexer->count);
        self::assertSame([], $publisher->lastNamespaces);
    }

    public function test_it_dedupes_same_namespace_reported_via_multiple_events(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'watch-ro-');
        self::assertNotFalse($file);

        try {
            file_put_contents($file, "(ns app\\core)\n");

            $info = new NamespaceInformation($file, 'app\\core', []);
            $build = new FakeBuildFacade([$info]);
            $run = new FakeRunFacade();
            $publisher = new RecordingPublisher();

            $orchestrator = new ReloadOrchestrator(
                new NamespaceResolver(),
                new NamespaceReloader($run, $build, $publisher),
                $run,
                new FakeProjectReindexer(),
                $publisher,
            );

            $reloaded = $orchestrator->handleChanges(
                [
                    new WatchEvent($file, WatchEvent::KIND_MODIFIED),
                    new WatchEvent($file, WatchEvent::KIND_MODIFIED),
                ],
                ['/src'],
            );

            self::assertSame(['app\\core'], $reloaded);
            self::assertSame(1, $run->evalFileCount);
        } finally {
            @unlink($file);
        }
    }

    public function test_it_tolerates_eval_failures_without_aborting_chain(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'watch-ro-');
        self::assertNotFalse($file);

        try {
            file_put_contents($file, "(ns app\\broken)\n");

            $infoA = new NamespaceInformation($file, 'app\\broken', []);
            $infoB = new NamespaceInformation($file . '-b', 'app\\healthy', []);

            $build = new FakeBuildFacade([$infoA, $infoB]);
            $run = new FakeRunFacade(throwOnCall: 1);
            $reindexer = new FakeProjectReindexer();
            $publisher = new RecordingPublisher();

            $orchestrator = new ReloadOrchestrator(
                new NamespaceResolver(),
                new NamespaceReloader($run, $build, $publisher),
                $run,
                $reindexer,
                $publisher,
            );

            $reloaded = $orchestrator->handleChanges(
                [new WatchEvent($file, WatchEvent::KIND_MODIFIED)],
                ['/src'],
            );

            self::assertSame(['app\\healthy'], $reloaded);
            self::assertSame(['boom'], $publisher->failures);
        } finally {
            @unlink($file);
        }
    }
}

final readonly class FakeBuildFacade implements BuildFacadeInterface
{
    /**
     * @param list<NamespaceInformation> $dependencies
     */
    public function __construct(
        private array $dependencies,
    ) {}

    public function refreshNamespaceScans(): void {}

    public function getDependenciesForNamespace(array $directories, array $ns): array
    {
        return $this->dependencies;
    }

    public function namespaceExists(string $namespace): bool
    {
        return false;
    }

    public function getNamespaceFromFile(string $filename): NamespaceInformation
    {
        throw new RuntimeException('not implemented');
    }

    public function getNamespaceFromDirectories(array $directories, bool $failOnInvalidNsForm = false): array
    {
        return [];
    }

    public function compileFile(string $src, string $dest): CompiledFile
    {
        throw new RuntimeException('not implemented');
    }

    public function evalFile(string $src): CompiledFile
    {
        throw new RuntimeException('not implemented');
    }

    public function flushCompiledCodeCache(): void {}

    public function compileProject(BuildOptions $options): array
    {
        return [];
    }

    public function clearCache(): array
    {
        return [];
    }

    public function getHealthCheck(): ModuleHealthCheckInterface
    {
        throw new RuntimeException('not implemented');
    }

    public function getOutputDirectory(): string
    {
        return '';
    }
}

final class FakeRunFacade implements RunFacadeInterface
{
    public int $evalFileCount = 0;

    public function __construct(
        private readonly int $throwOnCall = 0,
    ) {}

    public function prepareSourceAnalysis(): void {}

    public function evalFile(NamespaceInformation $info): void
    {
        ++$this->evalFileCount;
        if ($this->evalFileCount === $this->throwOnCall) {
            throw new RuntimeException('boom');
        }
    }

    public function flushCompiledCodeCache(): void {}

    public function beginPerTestCoverage(): ?string
    {
        return null;
    }

    public function perTestCoverageByLine(): array
    {
        return [];
    }

    public function endPerTestCoverage(): void {}

    public function structuredEval(string $phelCode, CompileOptions $compileOptions): EvalResult
    {
        return EvalResult::success(null);
    }

    public function runNamespace(string $namespace): void {}

    public function runFile(string $filename): void {}

    public function autoDetectEntryPoint(): ?string
    {
        return null;
    }

    public function eval(string $phelCode, CompileOptions $compileOptions): mixed
    {
        return null;
    }

    public function breakpoint(PersistentMapInterface $locals): void {}

    public function getAllPhelDirectories(): array
    {
        return [];
    }

    public function getDependenciesForNamespace(array $directories, array $ns): array
    {
        return [];
    }

    public function namespaceExists(string $namespace): bool
    {
        return false;
    }

    public function getDependenciesFromPaths(array $paths): array
    {
        return [];
    }

    public function getNamespaceFromFile(string $fileOrPath): NamespaceInformation
    {
        throw new RuntimeException('not implemented');
    }

    public function writeLocatedException(OutputInterface $output, CompilerException $e): void {}

    public function writeStackTrace(OutputInterface $output, Throwable $e, bool $showInternalFrames = false): void {}

    public function getAllNamespaces(): array
    {
        return [];
    }

    public function getLoadedNamespaces(): array
    {
        return [];
    }

    public function getVersion(): string
    {
        return 'test';
    }

    public function loadPhelNamespaces(?string $replStartupFile = null): void {}

    public function getModuleHealthChecks(): array
    {
        return [];
    }
}

final class FakeProjectReindexer implements ProjectReindexerInterface
{
    public int $count = 0;

    public function reindex(array $srcDirs): void
    {
        ++$this->count;
    }
}

final class RecordingPublisher implements ReloadEventPublisherInterface
{
    /** @var list<string> */
    public array $lastNamespaces = [];

    /** @var list<WatchEvent> */
    public array $lastEvents = [];

    /** @var list<string> */
    public array $failures = [];

    public function publish(array $events, array $reloadedNamespaces): void
    {
        $this->lastEvents = $events;
        $this->lastNamespaces = $reloadedNamespaces;
    }

    public function publishFailure(Throwable $error): void
    {
        $this->failures[] = $error->getMessage();
    }
}

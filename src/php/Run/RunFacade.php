<?php

declare(strict_types=1);

namespace Phel\Run;

use Gacela\Framework\AbstractFacade;
use Gacela\Framework\Health\ModuleHealthCheckInterface;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Run\Application\Bench\AbBenchRunner;
use Phel\Run\Application\Test\Coverage\CoverageDriver;
use Phel\Run\Application\Test\Coverage\CoverageReport;
use Phel\Run\Application\Test\Coverage\PerTestCoverageReport;
use Phel\Run\Application\Test\ParallelTestOrchestrator;
use Phel\Run\Domain\Config\EffectiveConfigResult;
use Phel\Run\Domain\Runner\NamespaceCollector;
use Phel\Run\Domain\Test\ChangeSelection;
use Phel\Shared\CompileOptions;
use Phel\Shared\Eval\EvalResult;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\Process\CpuCountDetector;
use Phel\Shared\Process\GitUnavailableException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @internal
 *
 * @extends AbstractFacade<RunFactory>
 */
#[ServiceMap(method: 'getFactory', className: RunFactory::class)]
final class RunFacade extends AbstractFacade implements RunFacadeInterface
{
    public function prepareSourceAnalysis(): void
    {
        $this->getFactory()->createSourceAnalysisPreparer()->prepare();
    }

    public function runNamespace(string $namespace): void
    {
        $this->getFactory()
            ->createNamespaceRunner()
            ->run($namespace);
    }

    public function runFile(string $filename): void
    {
        $this->getFactory()
            ->createFileRunner()
            ->run($filename);
    }

    public function getNamespaceFromFile(string $fileOrPath): NamespaceInformation
    {
        return $this->getFactory()
            ->getBuildFacade()
            ->getNamespaceFromFile($fileOrPath);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $runnerModules `phel.*` modules the caller runs the files with
     *
     * @return list<NamespaceInformation>
     */
    public function getDependenciesFromPaths(array $paths, array $runnerModules = NamespaceCollector::TEST_RUNNER_MODULES): array
    {
        return $this->getFactory()
            ->createNamespaceCollector()
            ->getDependenciesFromPaths($paths, $runnerModules);
    }

    public function getDependenciesForNamespace(array $directories, array $ns): array
    {
        return $this->getFactory()
            ->getBuildFacade()
            ->getDependenciesForNamespace($directories, $ns);
    }

    public function namespaceExists(string $namespace): bool
    {
        return $this->getFactory()
            ->createNamespaceCollector()
            ->exists($namespace);
    }

    public function evalFile(NamespaceInformation $info): void
    {
        $this->getFactory()
            ->getBuildFacade()
            ->evalFile($info->getFile());
    }

    public function flushCompiledCodeCache(): void
    {
        $this->getFactory()
            ->getBuildFacade()
            ->flushCompiledCodeCache();
    }

    public function eval(string $phelCode, CompileOptions $compileOptions = new CompileOptions()): mixed
    {
        return $this->getFactory()
            ->getCompilerFacade()
            ->eval($phelCode, $compileOptions);
    }

    /**
     * Enter the interactive breakpoint sub-REPL. Called by code compiled from
     * the `(break)` special form; blocks until the user resumes execution.
     *
     * @param PersistentMapInterface<mixed, mixed> $locals
     */
    public function breakpoint(PersistentMapInterface $locals): void
    {
        $this->getFactory()
            ->createBreakpointDebugger()
            ->enter($locals);
    }

    public function enableDebugLineTap(?string $phelFileFilter = null, string $logPath = './phel-debug.log'): void
    {
        $this->getFactory()
            ->getCompilerFacade()
            ->enableDebugLineTap($phelFileFilter, $logPath);
    }

    public function disableDebugLineTap(): void
    {
        $this->getFactory()
            ->getCompilerFacade()
            ->disableDebugLineTap();
    }

    public function structuredEval(string $phelCode, CompileOptions $compileOptions = new CompileOptions()): EvalResult
    {
        return $this->getFactory()
            ->createStructuredEvaluator()
            ->eval($phelCode, $compileOptions);
    }

    public function writeLocatedException(OutputInterface $output, CompilerException $e): void
    {
        $this->getFactory()
            ->getCommandFacade()
            ->writeLocatedException(
                $output,
                $e->getNestedException(),
                $e->getCodeSnippet(),
            );
    }

    public function writeStackTrace(OutputInterface $output, Throwable $e, bool $showInternalFrames = false): void
    {
        $this->getFactory()
            ->getCommandFacade()
            ->writeStackTrace($output, $e, $showInternalFrames);
    }

    public function getAllPhelDirectories(): array
    {
        return $this->getFactory()
            ->getCommandFacade()
            ->getAllPhelDirectories();
    }

    /**
     * Distinct, sorted namespace names declared across the project's source,
     * test, and vendor source directories. Powers shell completion for
     * `phel run` / `phel test`.
     *
     * @return list<string>
     */
    public function getAllNamespaces(): array
    {
        return $this->getFactory()
            ->createProjectNamespaceLister()
            ->listAll();
    }

    /**
     * @return list<NamespaceInformation>
     */
    public function getLoadedNamespaces(): array
    {
        return $this->getFactory()
            ->createNamespacesLoader()
            ->getLoadedNamespaces();
    }

    /**
     * The config a command of this process runs with, env vars and flags
     * applied, plus where it came from (`phel config`, `phel doctor`).
     */
    public function readEffectiveConfig(): EffectiveConfigResult
    {
        return $this->getFactory()
            ->createEffectiveConfigReader()
            ->read();
    }

    public function getVersion(): string
    {
        return $this->getFactory()
            ->createVersionResolver()
            ->resolve();
    }

    public function loadPhelNamespaces(?string $replStartupFile = null): void
    {
        $this->getFactory()
            ->createNamespaceLoader()
            ->loadPhelNamespaces($replStartupFile);
    }

    /**
     * Auto-detect the main entry point file from conventional locations.
     * Prefers main.phel (the default generated by `phel init`), falls back
     * to core.phel for older projects.
     *
     * @return string|null File path if found, null otherwise
     */
    public function autoDetectEntryPoint(): ?string
    {
        return $this->getFactory()
            ->createEntryPointDetector()
            ->detect();
    }

    public function createParallelTestOrchestrator(): ParallelTestOrchestrator
    {
        return $this->getFactory()->createParallelTestOrchestrator();
    }

    public function createCpuCountDetector(): CpuCountDetector
    {
        return $this->getFactory()->createCpuCountDetector();
    }

    /**
     * Runs `phel bench --ab`: the benchmarks of a git ref against those of
     * the working tree, interleaved.
     */
    public function createAbBenchRunner(): AbBenchRunner
    {
        return $this->getFactory()->createAbBenchRunner();
    }

    /**
     * The `.phel` files changed since `$ref` (null: uncommitted changes, or
     * the changes since the merge base with the default branch when clean)
     * and the test namespaces among `$infos` they can affect.
     *
     * @param list<NamespaceInformation> $infos
     *
     * @throws GitUnavailableException when not in a git repository
     */
    public function selectChangedTests(?string $ref, array $infos, string $projectDir): ChangeSelection
    {
        return $this->getFactory()
            ->createChangedTestSelector()
            ->select($ref, $infos, $projectDir);
    }

    /**
     * Runs `$runTests` once, then again on every change under the project's
     * source and test directories. Blocks until terminated; returns the exit
     * code of the most recent run.
     *
     * @param callable():int $runTests
     */
    public function runTestWatchLoop(callable $runTests, OutputInterface $output): int
    {
        return $this->getFactory()
            ->createTestWatchRunner()
            ->run($runTests, $output);
    }

    /**
     * @return list<ModuleHealthCheckInterface>
     */
    public function getModuleHealthChecks(): array
    {
        return $this->getFactory()->getModuleHealthChecks();
    }

    /**
     * Detect the loaded line-coverage driver (pcov preferred, else xdebug), or
     * null when neither extension is available.
     */
    public function detectCoverageDriver(): ?CoverageDriver
    {
        return $this->getFactory()->createCoverageDriver();
    }

    /**
     * Build a per-`.phel`-file coverage report from raw PHP line coverage.
     *
     * @param array<string, array<int, int>> $rawCoverage
     */
    public function buildCoverageReport(array $rawCoverage, string $driverName): CoverageReport
    {
        return $this->getFactory()
            ->createCoverageAggregator($driverName)
            ->aggregate($rawCoverage);
    }

    public function beginPerTestCoverage(): ?string
    {
        return $this->getFactory()->createPerTestCoverageSession()->begin();
    }

    public function perTestCoverageByLine(): array
    {
        return $this->getFactory()->createPerTestCoverageSession()->testsByLine();
    }

    public function endPerTestCoverage(): void
    {
        $this->getFactory()->createPerTestCoverageSession()->end();
    }

    /**
     * Attribute the PHP lines each test executed to `.phel` lines: which
     * lines each test covers and which tests cover each line.
     *
     * @param array<string, array<string, list<int>>> $hitLinesByTest testId => compiledPhpFile => PHP lines with hits
     */
    public function buildPerTestCoverageReport(array $hitLinesByTest, string $driverName): PerTestCoverageReport
    {
        return $this->getFactory()
            ->createCoverageAggregator($driverName)
            ->attribute($hitLinesByTest);
    }
}

<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use ArrayAccess;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use InvalidArgumentException;
use Phel;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Run\Application\Test\Coverage\CoverageDriver;
use Phel\Run\Application\Test\Coverage\PerTestCoverageCollector;
use Phel\Run\Application\Test\JunitOutput;
use Phel\Run\Application\Test\NamespacesWithTests;
use Phel\Run\Application\Test\SharedNamespaces;
use Phel\Run\Domain\QuotedNamespaceList;
use Phel\Run\Domain\Test\JunitOutputException;
use Phel\Run\Domain\Test\TestCommandOptions;
use Phel\Run\Domain\Test\TestNamespacePruner;
use Phel\Run\Domain\Test\UnknownReporterException;
use Phel\Run\RunFacade;
use Phel\Shared\CompileOptions;
use Phel\Shared\EnvVar;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\InvocationError;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\PathContainment;
use Phel\Shared\Printer\Printer;
use Phel\Shared\Process\GitUnavailableException;
use Phel\Shared\ResourceUsageFormatter;
use Phel\Shared\ScalarCoercion;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function filesize;
use function getcwd;
use function is_array;
use function is_file;
use function is_string;
use function sprintf;

/**
 * @method RunFacade getFacade()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: RunFacade::class)]
final class TestCommand extends Command
{
    use ServiceResolverAwareTrait;

    public const string COMMAND_NAME = 'test';

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setAliases(['t'])
            ->setDescription(
                'Tests the given files. If no filenames are provided all tests in the "tests" directory are executed',
            )
            ->setHelp(<<<'HELP'
Runs the test suite (all tests by default, or the files/namespaces you pass).

<info>Examples:</info>
  <comment>phel test</comment>                     Run every test
  <comment>phel test --filter=greet --parallel=auto</comment>   Filter by name, run in parallel
HELP);

        TestCommandOptionParser::addOptionsTo($this, fn(): array => $this->getFacade()->getAllNamespaces());
        StackTraceOption::addTo($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ((bool) $input->getOption(TestCommandOptionParser::OPT_WATCH)) {
            if ($input->getOption(TestCommandOptionParser::OPT_TIMEOUT) !== null) {
                return InvocationError::report($output, '--timeout cannot be combined with --watch.');
            }

            return $this->runWatchMode($output);
        }

        /** @var list<string> $requestedPaths */
        $requestedPaths = (array) $input->getArgument(TestCommandOptionParser::ARG_PATHS);
        if (!RequestedPaths::reportMissing($requestedPaths, $this->getFacade(), $output)) {
            return self::INVALID;
        }

        $optionParser = new TestCommandOptionParser();

        try {
            $workerCount = $optionParser->decideParallelism(
                $input,
                $output,
                $this->getFacade()->createCpuCountDetector(),
            );
            $options = $optionParser->collectOptions($input);
            $testOptions = TestCommandOptions::fromArray($options);
            $destination = $testOptions->junitOutput();
            if ($destination !== null && $testOptions->hasReporter('junit-xml')) {
                JunitOutput::checkDestination($destination);
            }

            $timeoutSeconds = $optionParser->decideTimeout(
                $input,
                $workerCount,
                $input->getOption(TestCommandOptionParser::OPT_COVERAGE) !== false,
            );
        } catch (InvalidArgumentException $invalidArgumentException) {
            return InvocationError::report($output, $invalidArgumentException->getMessage());
        }

        $feedback = TestLoadingFeedback::fromOutput($output);

        try {
            $feedback->discovering();
            /** @var list<string> $paths */
            $paths = (array) $input->getArgument(TestCommandOptionParser::ARG_PATHS);
            $namespacesInformation = $this->getFacade()->getDependenciesFromPaths($paths);
            $failFast = (bool) $input->getOption(TestCommandOptionParser::OPT_FAIL_FAST);
            /** @var list<string> $nsPatterns */
            $nsPatterns = (array) $input->getOption(TestCommandOptionParser::OPT_NS);
            $namespacesInformation = new TestNamespacePruner()->prune($namespacesInformation, $nsPatterns);

            $changed = $input->getOption(TestCommandOptionParser::OPT_CHANGED);
            if ($changed !== false) {
                $namespacesInformation = $this->pruneToChanged($output, $namespacesInformation, $changed);
                if ($namespacesInformation === []) {
                    return self::SUCCESS;
                }
            }

            $coverageRequested = $input->getOption(TestCommandOptionParser::OPT_COVERAGE) !== false;
            $coverageDriver = null;
            if ($coverageRequested) {
                $coverageDriver = $this->getFacade()->detectCoverageDriver();
                if (!$coverageDriver instanceof CoverageDriver) {
                    $output->writeln(
                        '<error>--coverage requires the pcov or xdebug extension; '
                        . CoverageDriver::unavailabilityReason() . '</error>',
                    );
                    return self::FAILURE;
                }
            }

            // Coverage runs serially: workers are separate processes whose
            // coverage cannot be merged here. Tell the user and fall back.
            if ($coverageDriver instanceof CoverageDriver && $workerCount !== null) {
                $output->writeln('<comment>--coverage is not supported with --parallel; running serially.</comment>');
                $workerCount = null;
            }

            if ($workerCount !== null) {
                // The workers evaluate the leaves (the test files) themselves,
                // each along the load order the parent ships in its frame.
                // Only what two workers could compile at the same time, i.e.
                // every namespace another one requires and every bundled
                // module, is evaluated here first, so a cold cache is warmed
                // once instead of raced (#3203).
                [$evaluated, $compileErrors] = $this->loadTestNamespaces(
                    SharedNamespaces::of($namespacesInformation),
                    $failFast,
                    $feedback,
                );
                $this->reportCompileErrors($this->outsideReport($output, $options), $compileErrors);

                $loadable = $this->withoutPhpUnitFixtures($namespacesInformation);
                if ($loadable === []) {
                    return ($compileErrors === []) ? self::SUCCESS : self::FAILURE;
                }

                $outcome = $this->getFacade()
                    ->createParallelTestOrchestrator()
                    ->run(NamespacesWithTests::of($loadable, $evaluated), $loadable, $options, $workerCount, $output, $timeoutSeconds);

                $this->writeResourceUsage($output, $options);

                if ($compileErrors !== [] || ($outcome->focused && $this->failsOnFocus($input, $output))) {
                    return self::FAILURE;
                }

                if ($outcome->ok && $this->failsOnNoMatch($outcome->total, $options, $paths, $output)) {
                    return self::FAILURE;
                }

                return $outcome->ok ? self::SUCCESS : $this->failedRun($output, $options);
            }

            [$filteredNamespaces, $compileErrors] = $this->loadTestNamespaces(
                $namespacesInformation,
                $failFast,
                $feedback,
            );

            $this->reportCompileErrors($this->outsideReport($output, $options), $compileErrors);

            $reportsLoadErrors = $testOptions->hasReporter('junit-xml') || $testOptions->hasReporter('tap');
            if ($filteredNamespaces === [] && !$reportsLoadErrors) {
                return ($compileErrors === []) ? self::SUCCESS : self::FAILURE;
            }

            $phelCode = $this->generatePhelTestCodeFromOptions($options, $filteredNamespaces, $reportsLoadErrors ? $compileErrors : []);
            $compileOptions = new CompileOptions()->setIsEnabledSourceMaps(false);
            $coverageFormat = ScalarCoercion::toString($input->getOption(TestCommandOptionParser::OPT_COVERAGE));

            // Per-test attribution starts and stops the driver around every
            // test through the `phel.test` event hook, so it must own the
            // driver: a run-wide start would be cut short by the first stop.
            $coverageOutput = new TestCoverageOutput();
            $perTestCoverage = null;
            if ($coverageDriver instanceof CoverageDriver && $coverageOutput->isPerTestCoverage($coverageFormat)) {
                $perTestCoverage = PerTestCoverageCollector::forDriver($coverageDriver);
                $perTestCoverage->install();
            } else {
                $coverageDriver?->start();
            }

            $result = $this->getFacade()->eval($phelCode, $compileOptions);
            if ($perTestCoverage instanceof PerTestCoverageCollector) {
                $coverageOutput->writeReport(
                    $output,
                    $this->getFacade()->buildPerTestCoverageReport($perTestCoverage->hitLinesByTest(), $perTestCoverage->driverName())->toJson(),
                    $input->getOption(TestCommandOptionParser::OPT_COVERAGE_OUTPUT),
                );
            } elseif ($coverageDriver instanceof CoverageDriver) {
                $coverageOutput->renderCoverage(
                    $output,
                    $this->getFacade()->buildCoverageReport($coverageDriver->stop(), $coverageDriver->name()),
                    $coverageFormat,
                    $input->getOption(TestCommandOptionParser::OPT_COVERAGE_OUTPUT),
                );
            }

            $this->writeResourceUsage($output, $options);

            if ($compileErrors !== []) {
                return self::FAILURE;
            }

            // `eval` returns the value of the generated test form, a Phel
            // vector `[successful? total focused?]` (ArrayAccess), or a plain array.
            $successful = false;
            $total = 0;
            $focused = false;
            if (is_array($result) || $result instanceof ArrayAccess) {
                $successful = (bool) ($result[0] ?? false);
                $total = ScalarCoercion::toInt($result[1] ?? null);
                $focused = (bool) ($result[2] ?? false);
            }

            if ($this->failsOnNoMatch($total, $options, $paths, $output)) {
                return self::FAILURE;
            }

            if ($focused && $this->failsOnFocus($input, $output)) {
                return self::FAILURE;
            }

            return $successful ? self::SUCCESS : $this->failedRun($output, $options);
        } catch (GitUnavailableException|JunitOutputException $e) {
            return InvocationError::report($output, $e->getMessage());
        } catch (CompilerException $e) {
            $this->getFacade()->writeLocatedException($this->outsideReport($output, $options), $e);
        } catch (Throwable $e) {
            // Evaluated code wraps what the generated test form throws.
            if ($e->getPrevious() instanceof UnknownReporterException || $e->getPrevious() instanceof JunitOutputException) {
                return InvocationError::report($output, $e->getPrevious()->getMessage());
            }

            $this->getFacade()->writeStackTrace($this->outsideReport($output, $options), $e, StackTraceOption::isEnabled($input));
        }

        return self::FAILURE;
    }

    /**
     * Names the way to run only the failed tests again. A CI runner starts
     * without the list, so the line has no use there.
     *
     * @param array<string, mixed> $options
     */
    private function failedRun(OutputInterface $output, array $options): int
    {
        $list = $options[TestCommandOptions::LAST_FAILED_FILE] ?? null;
        if (is_string($list) && is_file($list) && filesize($list) > 0 && !EnvVar::isOn('CI')) {
            $this->outsideReport($output, $options)
                ->writeln('<comment>Add --last-failed to run only the failed tests again.</comment>');
        }

        return self::FAILURE;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function writeResourceUsage(OutputInterface $output, array $options): void
    {
        $this->outsideReport($output, $options)
            ->writeln(new ResourceUsageFormatter()->resourceUsageSinceStartOfRequest());
    }

    /**
     * Where the lines that are not the report go: stderr when the reporter owns stdout.
     *
     * @param array<string, mixed> $options
     */
    private function outsideReport(OutputInterface $output, array $options): OutputInterface
    {
        return TestCommandOptions::fromArray($options)->ownsStdout() ? StandardError::of($output) : $output;
    }

    /**
     * A `^:focus` left in narrows the run to a few tests while everything
     * looks green. On a CI runner (`CI` set) or with `--fail-on-focus` that
     * is a failure, so it cannot slip through a merge; locally it is the
     * intended way to iterate and stays a notice.
     */
    private function failsOnFocus(InputInterface $input, OutputInterface $output): bool
    {
        $onCi = EnvVar::isOn('CI');
        if (!$onCi && !(bool) $input->getOption(TestCommandOptionParser::OPT_FAIL_ON_FOCUS)) {
            return false;
        }

        $output->writeln('<error>The run was narrowed by ^:focus; failing because ' . ($onCi ? 'CI is set' : '--fail-on-focus was given') . '. Remove the focus metadata to run everything.</error>');

        return true;
    }

    /**
     * `--changed[=<ref>]`: keeps only the test namespaces the changed files
     * can affect (and their dependency closure). Says what it selected, and
     * says so plainly when that is nothing, so a run that tests nothing is
     * never mistaken for a run that passed everything.
     *
     * @param list<NamespaceInformation> $namespacesInformation
     *
     * @return list<NamespaceInformation> empty when nothing is affected
     */
    private function pruneToChanged(OutputInterface $output, array $namespacesInformation, mixed $changed): array
    {
        $ref = is_string($changed) && $changed !== '' ? $changed : null;
        $selection = $this->getFacade()->selectChangedTests($ref, $namespacesInformation, getcwd() ?: '.');

        $output->writeln(sprintf(
            'Changed: %d file(s), affected: %d test namespace(s)',
            count($selection->changedFiles),
            count($selection->testNamespaces),
        ));

        if ($selection->testNamespaces === []) {
            $output->writeln('<comment>No test namespace is affected by the changed files; nothing to run.</comment>');

            return [];
        }

        return new TestNamespacePruner()->pruneTo($namespacesInformation, $selection->testNamespaces);
    }

    /**
     * Watch mode: re-runs this same invocation (minus --watch) as a subprocess
     * whenever a watched file changes, so each run starts from a clean runtime.
     */
    private function runWatchMode(OutputInterface $output): int
    {
        $command = new WatchRerunCommandBuilder()->build(
            ScalarCoercion::toStringList($_SERVER['argv'] ?? null),
            ScalarCoercion::toString($_SERVER['SCRIPT_FILENAME'] ?? null),
        );
        $runTests = static function () use ($command): int {
            $exitCode = 1;
            passthru($command, $exitCode);

            return $exitCode;
        };

        return $this->getFacade()->runTestWatchLoop($runTests, $output);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $paths
     */
    private function failsOnNoMatch(int $total, array $options, array $paths, OutputInterface $output): bool
    {
        if (!$this->isNoMatchWithSelectors($total, $options, $paths)) {
            return false;
        }

        $this->outsideReport($output, $options)->writeln('<error>No tests matched the given paths or selectors.</error>');

        return true;
    }

    /**
     * Returns true when the test set was explicitly narrowed AND zero tests ran.
     * Narrowing means explicit path arguments or selectors (--filter, --ns,
     * --include, --exclude, --last-failed / --only-tests). Structural options
     * (--fail-fast, --reporter, etc.) are ignored. Running zero tests against
     * an explicit narrowing must fail loudly instead of passing silently.
     *
     * @param array<string, mixed> $options
     * @param list<string>         $paths
     */
    private function isNoMatchWithSelectors(int $total, array $options, array $paths): bool
    {
        if ($total > 0) {
            return false;
        }

        // --list never executes tests, so the run-total is always zero there;
        // the listing itself is the result.
        if (!empty($options[TestCommandOptions::LIST_ONLY])) {
            return false;
        }

        $filters = $options[TestCommandOptions::FILTERS] ?? [];
        $nsPatterns = $options[TestCommandOptions::NS_PATTERNS] ?? [];
        $includes = $options[TestCommandOptions::INCLUDE] ?? [];
        $excludes = $options[TestCommandOptions::EXCLUDE] ?? [];
        $onlyTests = $options[TestCommandOptions::ONLY_TESTS] ?? [];

        return $paths !== []
            || $filters !== []
            || $nsPatterns !== []
            || $includes !== []
            || $excludes !== []
            || $onlyTests !== [];
    }

    /**
     * Evaluates each discovered namespace, suppressing load-phase output and
     * skipping PHPUnit-only fixtures. Returns the namespaces that compiled
     * cleanly alongside the errors collected from the rest. With $failFast the
     * first failure rethrows after restoring the output buffer and feedback.
     *
     * @param list<NamespaceInformation> $namespacesInformation
     *
     * @return array{0: list<NamespaceInformation>, 1: list<array{0: NamespaceInformation, 1: Throwable}>}
     */
    private function loadTestNamespaces(
        array $namespacesInformation,
        bool $failFast,
        TestLoadingFeedback $feedback,
    ): array {
        $feedback->startLoading(count($namespacesInformation));
        ob_start();
        $filteredNamespaces = [];
        $compileErrors = [];
        foreach ($namespacesInformation as $info) {
            $feedback->advance($info->getNamespace());
            if (self::isPhpUnitFixture($info)) {
                continue;
            }

            try {
                $this->getFacade()->evalFile($info);
                $filteredNamespaces[] = $info;
            } catch (Throwable $e) {
                if ($failFast) {
                    ob_end_clean();
                    $feedback->finishLoading();
                    throw $e;
                }

                $compileErrors[] = [$info, $e];
            }
        }

        ob_end_clean();
        $feedback->finishLoading();

        return [$filteredNamespaces, $compileErrors];
    }

    /**
     * @param list<NamespaceInformation> $namespacesInformation
     *
     * @return list<NamespaceInformation>
     */
    private function withoutPhpUnitFixtures(array $namespacesInformation): array
    {
        return array_values(array_filter(
            $namespacesInformation,
            static fn(NamespaceInformation $info): bool => !self::isPhpUnitFixture($info),
        ));
    }

    /**
     * These fixtures are PHPUnit-only; evaluating them as Phel namespaces is wrong.
     */
    private static function isPhpUnitFixture(NamespaceInformation $info): bool
    {
        $paths = new PathContainment();

        return $paths->contains($info->getFile(), 'tests/php/Integration/')
            || $paths->contains($info->getFile(), 'tests/php/Benchmark/');
    }

    /**
     * @param list<array{0: NamespaceInformation, 1: Throwable}> $compileErrors
     */
    private function reportCompileErrors(OutputInterface $output, array $compileErrors): void
    {
        if ($compileErrors === []) {
            return;
        }

        foreach ($compileErrors as [$info, $e]) {
            $output->writeln(sprintf('<error>Failed to compile %s</error>', $info->getFile()));
            if ($e instanceof CompilerException) {
                $this->getFacade()->writeLocatedException($output, $e);
            } else {
                $this->getFacade()->writeStackTrace($output, $e);
            }
        }

        $output->writeln(sprintf(
            '<comment>Skipped %d file(s) due to compile errors; continuing with the rest.</comment>',
            count($compileErrors),
        ));
    }

    /**
     * @param array<string, mixed>                               $options
     * @param list<NamespaceInformation>                         $namespacesInformation
     * @param list<array{0: NamespaceInformation, 1: Throwable}> $loadErrors            for the reports that a machine reads
     */
    private function generatePhelTestCodeFromOptions(array $options, array $namespacesInformation, array $loadErrors): string
    {
        $testOptions = TestCommandOptions::fromArray($options);
        $phelOptions = $testOptions->asPhelHashMap();
        if ($loadErrors !== []) {
            $phelOptions = sprintf('(phel.core/assoc %s :load-errors %s)', $phelOptions, Printer::readable()->print(Phel::vector(array_map(
                static fn(array $error): PersistentMapInterface => Phel::map(
                    Phel::keyword('ns'),
                    $error[0]->getNamespace(),
                    Phel::keyword('file'),
                    $error[0]->getFile(),
                    Phel::keyword('message'),
                    $error[1]->getMessage(),
                ),
                $loadErrors,
            ))));
        }

        // Runs in the namespace loaded last, which can have excluded or
        // redefined any core name, so every one is qualified.
        return sprintf(
            '(do (phel.test/run-tests %s %s) [(phel.test/successful?) (:total (:counts (phel.test/get-stats))) (phel.test/focused-run?)])',
            $testOptions->ownsStdout() ? sprintf('(phel.core/assoc %s :output-to-stderr true)', $phelOptions) : $phelOptions,
            QuotedNamespaceList::of($namespacesInformation),
        );
    }
}

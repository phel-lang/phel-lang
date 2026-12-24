<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Closure;
use InvalidArgumentException;
use Phel\Lang\ProfilerHookInterface;
use Phel\Lang\Registry;
use Phel\Run\Domain\Test\TestCommandOptions;
use Phel\Shared\NumericOption;
use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\Process\CpuCountDetector;
use Phel\Shared\ProjectRootResolver;
use Phel\Shared\ScalarCoercion;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function array_diff;
use function getcwd;
use function getenv;
use function in_array;
use function is_numeric;
use function is_string;
use function sprintf;
use function strtolower;

/**
 * @internal
 */
final readonly class TestCommandOptionParser
{
    public const string ARG_PATHS = 'paths';

    public const string OPT_FILTER = 'filter';

    public const string OPT_TESTDOX = 'testdox';

    public const string OPT_FAIL_FAST = 'fail-fast';

    public const string OPT_STACK_TRACE = StackTraceOption::NAME;

    public const string OPT_REPORTER = 'reporter';

    public const array BUILT_IN_REPORTERS = ['default', 'testdox', 'dot', 'tap', 'junit-xml', 'github'];

    public const string OPT_OUTPUT = 'output';

    public const string OPT_INCLUDE = 'include';

    public const string OPT_EXCLUDE = 'exclude';

    public const string OPT_NS = 'ns';

    public const string OPT_LIST = 'list';

    public const string OPT_LAST_FAILED = 'last-failed';

    public const string OPT_SLOWEST = 'slowest';

    public const string OPT_REPEAT = 'repeat';

    public const string OPT_SEED = 'seed';

    public const string OPT_RANDOM_ORDER = 'random-order';

    public const string OPT_PARALLEL = 'parallel';

    public const string OPT_TIMEOUT = 'timeout';

    public const string OPT_WATCH = 'watch';

    public const string OPT_CHANGED = 'changed';

    public const string OPT_FAIL_ON_FOCUS = 'fail-on-focus';

    public const string OPT_COVERAGE = 'coverage';

    public const string OPT_COVERAGE_OUTPUT = 'coverage-output';

    private const string LAST_FAILED_FILENAME = 'last-failed.txt';

    /**
     * @param Closure(): list<string> $namespaces
     */
    public static function addOptionsTo(Command $command, Closure $namespaces): void
    {
        $command->addArgument(
            self::ARG_PATHS,
            InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
            'The file paths that you want to test.',
            [],
            $namespaces,
        )->addOption(
            self::OPT_FILTER,
            'f',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            "Regex or substring matched against test names. Repeatable; matches are OR'd.",
            [],
        )->addOption(
            self::OPT_TESTDOX,
            null,
            InputOption::VALUE_NONE,
            'Report test execution progress in TestDox format. Shortcut for --reporter=testdox.',
        )->addOption(
            self::OPT_FAIL_FAST,
            null,
            InputOption::VALUE_NONE,
            'Stop running tests after the first failure or error.',
        )->addOption(
            self::OPT_REPORTER,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Reporter to emit test events through. Repeatable. Built-ins: default, testdox, dot, tap, junit-xml, github (workflow-command annotations; added next to the default one when GITHUB_ACTIONS is set).',
            [],
            self::BUILT_IN_REPORTERS,
        )->addOption(
            self::OPT_OUTPUT,
            'o',
            InputOption::VALUE_REQUIRED,
            'Write the junit-xml reporter to a file instead of stdout.',
        )->addOption(
            self::OPT_INCLUDE,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            "Tag name (e.g. integration). Only tests carrying this tag run. Repeatable; tags are OR'd.",
            [],
        )->addOption(
            self::OPT_EXCLUDE,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Tag name (e.g. slow). Tests carrying this tag are skipped. Repeatable; wins over --include.',
            [],
        )->addOption(
            self::OPT_NS,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            "Namespace glob (e.g. phel.http.*). Repeatable; globs are OR'd. `*` matches one segment, `**` any.",
            [],
            $namespaces,
        )->addOption(
            self::OPT_LIST,
            null,
            InputOption::VALUE_NONE,
            'List discovered tests after applying filters/selectors. Does not run them.',
        )->addOption(
            self::OPT_LAST_FAILED,
            null,
            InputOption::VALUE_NONE,
            'Re-run only tests that failed on the previous run. Reads `<phel-dir>/last-failed.txt` from the current project. Combine with --repeat to hammer flaky tests.',
        )->addOption(
            self::OPT_SLOWEST,
            null,
            InputOption::VALUE_REQUIRED,
            'Print the N slowest tests after the summary. 0 disables.',
            0,
        )->addOption(
            self::OPT_REPEAT,
            null,
            InputOption::VALUE_REQUIRED,
            'Run the selected tests N times in a row. Useful for catching flaky tests. Must be >= 1.',
            1,
        )->addOption(
            self::OPT_SEED,
            null,
            InputOption::VALUE_REQUIRED,
            'Integer seed for the test-order RNG. Printed at the start of every randomized run so failures can be reproduced.',
        )->addOption(
            self::OPT_RANDOM_ORDER,
            null,
            InputOption::VALUE_NONE,
            'Shuffle the order of tests within each namespace. Uses --seed when provided, otherwise picks a fresh random seed.',
        )->addOption(
            self::OPT_PARALLEL,
            null,
            InputOption::VALUE_REQUIRED,
            'Run namespaces in parallel using subprocess workers. Accepts an integer worker count, "auto" (CPU detection capped at 8), or "max" (every core the kernel reports, uncapped). Auto-disabled for --reporter=tap, --list, or when a profiler hook is installed.',
            null,
            ['auto', 'max'],
        )->addOption(
            self::OPT_TIMEOUT,
            null,
            InputOption::VALUE_REQUIRED,
            'With --parallel: seconds one namespace may run. A namespace past the limit is stopped and reported as an error naming the last test that started; the rest of the run continues. No limit by default.',
        )->addOption(
            self::OPT_WATCH,
            null,
            InputOption::VALUE_NONE,
            'Re-run the selected tests whenever a .phel file (or phel-config.php) under the project source/test directories changes. Press Ctrl+C to stop.',
        )->addOption(
            self::OPT_FAIL_ON_FOCUS,
            null,
            InputOption::VALUE_NONE,
            'Exit non-zero when the run was narrowed by a ^:focus test (always the case when the CI environment variable is set).',
        )->addOption(
            self::OPT_CHANGED,
            null,
            InputOption::VALUE_OPTIONAL,
            'Run only the test namespaces affected by changed files: the tests of the changed namespaces and of everything that requires them. Without a value: the uncommitted changes, or the changes since the merge base with the default branch when the tree is clean. With a value: `git diff <ref>`. Untracked files count.',
            false,
        )->addOption(
            self::OPT_COVERAGE,
            null,
            InputOption::VALUE_OPTIONAL,
            'Collect line coverage (via pcov or xdebug) mapped back to .phel sources. Value is the format: "text" (default), "clover", "html", or "per-test". "html" writes a static report to var/coverage/ (override with "html:<dir>"). "per-test" writes JSON with the lines each test executed and the tests behind each line.',
            false,
            ['text', 'clover', 'html', 'per-test'],
        )->addOption(
            self::OPT_COVERAGE_OUTPUT,
            null,
            InputOption::VALUE_REQUIRED,
            'Write the coverage report to a file instead of stdout (use with --coverage=clover for CI). With --coverage=html the value is the report directory.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function collectOptions(InputInterface $input): array
    {
        $output = $input->getOption(self::OPT_OUTPUT);
        $listOnly = (bool) $input->getOption(self::OPT_LIST);
        $lastFailed = (bool) $input->getOption(self::OPT_LAST_FAILED);

        $lastFailedFile = $this->lastFailedFilePath();

        if (!$listOnly && $lastFailedFile !== null) {
            PhelProjectDirectory::ensure(ProjectRootResolver::resolveFromCwd((string) getcwd()));
        }

        return [
            TestCommandOptions::FILTER => null,
            TestCommandOptions::TESTDOX => (bool) $input->getOption(self::OPT_TESTDOX),
            TestCommandOptions::FAIL_FAST => (bool) $input->getOption(self::OPT_FAIL_FAST),
            TestCommandOptions::STACK_TRACE => (bool) $input->getOption(self::OPT_STACK_TRACE),
            TestCommandOptions::REPORTERS => $this->reporters($input),
            TestCommandOptions::JUNIT_OUTPUT => is_string($output) ? $output : null,
            TestCommandOptions::INCLUDE => (array) $input->getOption(self::OPT_INCLUDE),
            TestCommandOptions::EXCLUDE => (array) $input->getOption(self::OPT_EXCLUDE),
            TestCommandOptions::NS_PATTERNS => (array) $input->getOption(self::OPT_NS),
            TestCommandOptions::FILTERS => (array) $input->getOption(self::OPT_FILTER),
            TestCommandOptions::LIST_ONLY => $listOnly,
            TestCommandOptions::ONLY_TESTS => $lastFailed ? $this->readLastFailed() : [],
            TestCommandOptions::LAST_FAILED_FILE => $listOnly ? null : $lastFailedFile,
            TestCommandOptions::SLOWEST => NumericOption::wholeNumber($input, self::OPT_SLOWEST, 0) ?? 0,
            TestCommandOptions::REPEAT => NumericOption::wholeNumber($input, self::OPT_REPEAT, 1) ?? 1,
            TestCommandOptions::SEED => $this->parseSeed($input),
            TestCommandOptions::RANDOM_ORDER => (bool) $input->getOption(self::OPT_RANDOM_ORDER),
        ];
    }

    /**
     * Returns the parallel worker count, or null when the run must stay
     * serial. Auto-disable rules:
     *  - `--parallel` not passed
     *  - `--parallel=1` (explicit one-worker run)
     *  - `--reporter=tap` (TAP requires monotonic counter across all tests)
     *  - `--list` (discovery only, no execution)
     *  - Registry profiler hook installed (counts run in parent only)
     */
    public function decideParallelism(InputInterface $input, OutputInterface $output, CpuCountDetector $detector): ?int
    {
        $raw = $input->getOption(self::OPT_PARALLEL);
        if ($raw === null || $raw === '') {
            return null;
        }

        $disabledReason = $this->parallelDisabledReason($input);
        if ($disabledReason !== null) {
            if ($output->isVerbose()) {
                StandardError::of($output)->writeln(sprintf('<comment>Ignoring --parallel: %s.</comment>', $disabledReason));
            }

            return null;
        }

        if (is_string($raw)) {
            $keyword = strtolower($raw);
            if ($keyword === 'auto') {
                return $detector->detect();
            }

            if ($keyword === 'max') {
                return $detector->detectMax();
            }
        }

        if (!is_numeric($raw)) {
            throw new InvalidArgumentException(sprintf(
                '--parallel must be an integer >= 1, "auto", or "max", got %s.',
                ScalarCoercion::toString($raw),
            ));
        }

        $value = (int) $raw;
        if ($value < 1) {
            throw new InvalidArgumentException(sprintf('--parallel must be >= 1, got %d.', $value));
        }

        return $value === 1 ? null : $value;
    }

    /**
     * Seconds a parallel worker may spend on one namespace, or null for no limit.
     * One process cannot interrupt its own busy loop without pcntl, which
     * Windows lacks, so a serial run has no way to honour it.
     *
     * @throws InvalidArgumentException when the value is not a whole number of
     *                                  at least 1, or the run will be serial
     */
    public function decideTimeout(InputInterface $input, ?int $workerCount, bool $coverageRequested): ?int
    {
        $timeout = NumericOption::wholeNumber($input, self::OPT_TIMEOUT, 1);
        if ($timeout === null) {
            return null;
        }

        if ($workerCount === null || $coverageRequested) {
            throw new InvalidArgumentException('--timeout needs a parallel run: pass --parallel with 2 or more workers, without --coverage, --list or --reporter=tap.');
        }

        return $timeout;
    }

    /**
     * The reporters `phel.test` will run. On a GitHub Actions runner the
     * `github` reporter (inline annotations, step summary) joins the one the
     * run would have used anyway; an explicit `--reporter` is taken as is.
     *
     * @return list<string>
     */
    private function reporters(InputInterface $input): array
    {
        /** @var list<string> $explicit */
        $explicit = (array) $input->getOption(self::OPT_REPORTER);
        if ($explicit !== [] || getenv('GITHUB_ACTIONS') !== 'true') {
            return $explicit;
        }

        $base = (bool) $input->getOption(self::OPT_TESTDOX) ? 'testdox' : 'default';

        return [$base, 'github'];
    }

    private function parallelDisabledReason(InputInterface $input): ?string
    {
        if ((bool) $input->getOption(self::OPT_LIST)) {
            return '--list bypasses execution';
        }

        /** @var list<string> $reporters */
        $reporters = (array) $input->getOption(self::OPT_REPORTER);
        if (in_array('tap', $reporters, true)) {
            return 'TAP reporter requires a monotonic test counter';
        }

        if (array_diff($reporters, self::BUILT_IN_REPORTERS) !== []) {
            return 'a custom reporter is registered by the test code this process loads';
        }

        if (Registry::getProfilerHook() instanceof ProfilerHookInterface) {
            return 'profiler hook only collects counts in the parent process';
        }

        return null;
    }

    private function lastFailedFilePath(): ?string
    {
        $cwd = getcwd();
        if (!is_string($cwd)) {
            return null;
        }

        return PhelProjectDirectory::path(ProjectRootResolver::resolveFromCwd($cwd), self::LAST_FAILED_FILENAME);
    }

    private function parseSeed(InputInterface $input): ?int
    {
        if ($input->getOption(self::OPT_SEED) === '') {
            return null;
        }

        return NumericOption::wholeNumber($input, self::OPT_SEED, 0);
    }

    /**
     * @return list<string>
     */
    private function readLastFailed(): array
    {
        $path = $this->lastFailedFilePath();
        if ($path === null || !is_file($path)) {
            return [];
        }

        $contents = @file_get_contents($path);
        if (!is_string($contents) || $contents === '') {
            return [];
        }

        $entries = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $entries[] = $line;
            }
        }

        return $entries;
    }
}

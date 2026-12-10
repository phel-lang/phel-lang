<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mutate;

use Override;
use Phel\Mutate\Application\MutantWorker;
use Phel\Mutate\Application\MutationRunner;
use Phel\Mutate\Infrastructure\Command\MutateWorkerCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_column;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function sprintf;
use function stream_get_contents;
use function sys_get_temp_dir;

use const JSON_THROW_ON_ERROR;

/**
 * A mutant that allocates past the worker's memory_limit must die on it and
 * be scored killed, and a fresh worker must take the next mutant. The runner
 * is driven from a script so the worker can get a limit small enough to keep
 * this test cheap; `phel mutate` always uses `MutateConfig::WORKER_MEMORY_LIMIT`.
 * The mutation driver reports through a file, so nothing the project or the
 * standard library prints while loading can corrupt the result.
 */
final class WorkerMemoryLimitTest extends TestCase
{
    private const string TEST_MEMORY_LIMIT = '256M';

    /** Gives the memory limit, not the deadline, time to end the runaway mutant on a busy machine. */
    private const int TIMEOUT_FACTOR = 2000;

    private string $projectDir;

    private string $repoRoot;

    /** What the last mutation driver printed: the project's own output, never the result. */
    private string $driverStdout = '';

    #[Override]
    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 4);
        $this->projectDir = sys_get_temp_dir() . '/phel-mutate-memory-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir . '/src/app', 0o755, true);
        mkdir($this->projectDir . '/tests/app', 0o755, true);
        mkdir($this->projectDir . '/vendor', 0o755, true);
        file_put_contents(
            $this->projectDir . '/vendor/autoload.php',
            sprintf("<?php return require '%s/vendor/autoload.php';\n", $this->repoRoot),
        );
        file_put_contents(
            $this->projectDir . '/phel-config.php',
            "<?php\nreturn new \\Phel\\Config\\PhelConfig()\n"
            . "    ->withSrcDirs(['src'])->withTestDirs(['tests'])->withVendorDir('');\n",
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->projectDir));
    }

    public function test_a_mutant_that_allocates_past_the_limit_is_killed_and_a_new_worker_runs_the_next(): void
    {
        $this->writeGrowingProject();

        $results = $this->runMutants(['memory_limit=-1'], self::TEST_MEMORY_LIMIT);

        self::assertSame(['(- 130 127) -> (+ 130 127)', '(* 2 x) -> (/ 2 x)'], array_column($results, 'description'));
        [$runaway, $next] = $results;
        self::assertSame('killed', $runaway['verdict'], (string) $runaway['detail']);
        self::assertStringContainsString('Allowed memory size', (string) $runaway['detail']);
        self::assertSame('killed', $next['verdict'], (string) $next['detail']);
        self::assertStringNotContainsString('the worker died', (string) $next['detail'], 'the replacement worker must run the tests');
        self::assertStringContainsString('printed while loading', $this->driverStdout, 'the project must print, or this no longer proves the result survives it');
    }

    public function test_a_worker_never_gets_more_than_the_ceiling_the_parent_was_started_with(): void
    {
        $this->writeGrowingProject();

        $results = $this->runMutants(['max_memory_limit=256M', 'memory_limit=256M']);

        self::assertSame('killed', $results[0]['verdict'], (string) $results[0]['detail']);
        self::assertStringContainsString('Allowed memory size of 268435456 bytes', (string) $results[0]['detail']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostMemoryLimits(): iterable
    {
        // Above the ceiling, PHP warns at startup, before any Phel code runs.
        yield 'above the ceiling' => ['1G'];
        // Below what loading `bin/phel` needs, before the worker sets its own limit.
        yield 'below what bootstrap needs' => ['8M'];
    }

    #[DataProvider('hostMemoryLimits')]
    public function test_a_factory_built_worker_starts_whatever_the_host_memory_limit(string $hostMemoryLimit): void
    {
        mkdir($this->projectDir . '/ini');
        file_put_contents($this->projectDir . '/ini/host.ini', sprintf("memory_limit=%s\ndisplay_errors=1\n", $hostMemoryLimit));
        $script = $this->projectDir . '/spawn-worker.php';
        file_put_contents($script, <<<'SCRIPT'
        <?php
        require $argv[1] . '/vendor/autoload.php';

        $worker = \Phel\Mutate\Application\MutantWorker::spawn(new \Phel\Mutate\MutateFactory()->workerCommand($argv[1] . '/bin/phel'));
        try {
            echo json_encode($worker->request(['type' => 'load', 'files' => [], 'tests' => []], 60.0) ?? ['stderr' => $worker->readStderr()]);
        } catch (\Phel\Mutate\Domain\Exception\WorkerFailedException $e) {
            echo json_encode(['error' => $e->getMessage()]);
        } finally {
            $worker->terminate();
        }
        SCRIPT);

        exec(sprintf(
            'cd %s && PHP_INI_SCAN_DIR=%s php -d max_memory_limit=512M -d memory_limit=512M %s %s 2>&1',
            escapeshellarg($this->repoRoot),
            escapeshellarg($this->scanDirsWith($this->projectDir . '/ini')),
            escapeshellarg($script),
            escapeshellarg($this->repoRoot),
        ), $output, $exitCode);

        self::assertSame(0, $exitCode, implode("\n", $output));
        self::assertSame('{"ok":true}', implode("\n", $output));
    }

    public function test_the_factory_reads_the_parent_ceiling_as_php_does(): void
    {
        exec(sprintf(
            'php -d max_memory_limit=+256M -r %s %s 2>&1',
            escapeshellarg('require $argv[1] . "/vendor/autoload.php"; echo json_encode(new \\Phel\\Mutate\\MutateFactory()->workerCommand("phel"));'),
            escapeshellarg($this->repoRoot),
        ), $output, $exitCode);

        self::assertSame(0, $exitCode, implode("\n", $output));
        $command = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($command);
        self::assertContains('max_memory_limit=268435456', $command);
        self::assertContains('memory_limit=268435456', $command);
    }

    public function test_a_worker_that_cannot_start_fails_the_run_with_its_reason_and_scores_nothing(): void
    {
        file_put_contents($this->projectDir . '/src/app/calc.phel', "(ns app.calc)\n\n(defn twice [x]\n  (* 2 x))\n");
        file_put_contents(
            $this->projectDir . '/tests/app/calc_test.phel',
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as c))\n\n(deftest doubles\n  (is (= 6 (c/twice 3))))\n",
        );

        $results = $this->runMutants(['memory_limit=-1'], '-1');

        self::assertArrayHasKey('error', $results);
        self::assertStringContainsString('could not load the project', (string) $results['error']);
        self::assertStringContainsString('Invalid worker memory limit "-1"', (string) $results['error']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function memoryLimits(): iterable
    {
        yield 'gigabytes' => ['3G', 0];
        yield 'lowercase unit, as php.ini allows' => ['3g', 0];
        yield 'megabytes' => ['512M', 0];
        yield 'bytes' => ['1073741824', 0];
        yield 'unlimited' => ['-1', 1];
        yield 'zero' => ['0', 1];
        yield 'negative' => ['-2', 1];
        yield 'empty' => ['', 1];
        yield 'not a size' => ['garbage', 1];
        yield 'two-letter unit' => ['3GB', 1];
        yield 'below what the worker already uses' => ['1M', 1];
        yield 'bytes past PHP_INT_MAX, which PHP reads as unlimited' => ['18446744073709551615', 1];
        yield 'gigabytes past PHP_INT_MAX' => ['8589934592G', 1];
    }

    #[DataProvider('memoryLimits')]
    public function test_the_worker_accepts_only_a_finite_memory_limit(string $limit, int $exitCode): void
    {
        $process = proc_open(
            [PHP_BINARY, $this->repoRoot . '/bin/phel', MutateWorkerCommand::COMMAND_NAME, '--' . MutateWorkerCommand::OPT_MEMORY_LIMIT . '=' . $limit],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame($exitCode, proc_close($process), $stderr);
        self::assertSame('', $stdout);
    }

    public function test_a_worker_under_a_lower_system_ceiling_still_answers_with_frames(): void
    {
        $worker = MutantWorker::spawn([
            PHP_BINARY,
            '-d', 'max_memory_limit=512M',
            '-d', 'memory_limit=512M',
            '-d', 'display_errors=1',
            $this->repoRoot . '/bin/phel',
            MutateWorkerCommand::COMMAND_NAME,
        ]);

        try {
            self::assertSame(['ok' => true], $worker->request(['type' => MutationRunner::TYPE_LOAD, 'files' => [], 'tests' => []], 60.0));
        } finally {
            $worker->terminate();
        }
    }

    /**
     * @param list<string> $parentIni   `-d` settings of the process that drives the runner
     * @param string       $memoryLimit the worker's `--memory-limit`, none when empty
     *
     * @return array<array-key, mixed> one entry per mutant, or `error` when the run stopped
     */
    private function runMutants(array $parentIni, string $memoryLimit = ''): array
    {
        $script = $this->projectDir . '/run-mutants.php';
        file_put_contents($script, <<<'SCRIPT'
        <?php
        require getcwd() . '/vendor/autoload.php';

        use Phel\Mutate\Application\MutantWorker;
        use Phel\Mutate\Application\MutationRunner;
        use Phel\Mutate\Domain\Exception\WorkerFailedException;
        use Phel\Mutate\Domain\MutantResult;
        use Phel\Mutate\Domain\MutateOptions;
        use Phel\Mutate\Infrastructure\Command\MutateWorkerCommand;
        use Phel\Mutate\MutateFacade;
        use Phel\Mutate\MutateFactory;

        [, $phelBinary, $memoryLimit, $timeoutFactor, $resultFile] = $argv;
        \Phel\Shared\OptimizationLevel::pin(0);
        \Phel::bootstrap(getcwd());

        $facade = new MutateFacade();
        $options = new MutateOptions(paths: ['src'], mutators: ['arith']);
        $plan = $facade->plan($options);
        $mutants = $facade->generate($plan, $options);
        $facade->warm($plan);

        $command = new MutateFactory()->workerCommand($phelBinary);
        if ($memoryLimit !== '') {
            $command[] = '--' . MutateWorkerCommand::OPT_MEMORY_LIMIT . '=' . $memoryLimit;
        }

        $runner = new MutationRunner(static fn(): MutantWorker => MutantWorker::spawn($command), $plan->loadOrder, $plan->testNamespaces, (float) $timeoutFactor);

        // The result goes to a file: stdout also carries whatever the
        // project prints while it loads.
        try {
            $result = array_map(static fn(MutantResult $r): array => [
                'description' => $r->mutant->description,
                'verdict' => $r->verdict->value,
                'detail' => $r->detail,
            ], $runner->run($mutants)->results);
        } catch (WorkerFailedException $e) {
            $result = ['error' => $e->getMessage()];
        }

        file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
        SCRIPT);

        $stderrFile = $this->projectDir . '/stderr.txt';
        $resultFile = $this->projectDir . '/result.json';
        $cmd = sprintf(
            'cd %s && php%s %s %s %s %d %s 2>%s',
            escapeshellarg($this->projectDir),
            implode('', array_map(static fn(string $ini): string => ' -d ' . escapeshellarg($ini), $parentIni)),
            escapeshellarg($script),
            escapeshellarg($this->repoRoot . '/bin/phel'),
            escapeshellarg($memoryLimit),
            self::TIMEOUT_FACTOR,
            escapeshellarg($resultFile),
            escapeshellarg($stderrFile),
        );
        exec($cmd, $output, $exitCode);
        $text = implode("\n", $output);
        $stderr = (string) @file_get_contents($stderrFile);
        self::assertSame(0, $exitCode, $text . "\n" . $stderr);

        self::assertFileExists($resultFile, $text . "\n" . $stderr);
        $this->driverStdout = $text;

        $results = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($results, $text . "\n" . $stderr);

        return $results;
    }

    private function writeGrowingProject(): void
    {
        // `(- 130 127)` -> `(+ 130 127)` keeps 257 MiB: past a 256M limit,
        // yet small enough to finish, and fail its test, if the limit is missing.
        file_put_contents($this->projectDir . '/src/app/grow.phel', <<<'PHEL'
        (ns app.grow)

        (defn fill [n]
          (loop [acc [] i 0]
            (if (< i n)
              (recur (conj acc (php/str_repeat "x" 1048576)) (inc i))
              (count acc))))

        (defn blocks []
          (fill (- 130 127)))

        (defn twice [x]
          (* 2 x))

        ;; Loading a namespace may print, as a scratch file left in a source
        ;; directory does. It must not reach the result the driver reports.
        (print "printed while loading")

        PHEL);
        file_put_contents($this->projectDir . '/tests/app/grow_test.phel', <<<'PHEL'
        (ns app.grow-test
          (:require phel.test :refer [deftest is])
          (:require app.grow :as g))

        (deftest blocks-counts
          (is (= 3 (g/blocks))))

        (deftest twice-doubles
          (is (= 6 (g/twice 3))))

        PHEL);
    }

    /**
     * An empty element keeps PHP's compiled-in scan dir, where CI images load
     * extensions such as phar; naming only the new dir would drop them.
     */
    private function scanDirsWith(string $dir): string
    {
        $current = getenv('PHP_INI_SCAN_DIR');

        return ($current === false ? '' : $current) . PATH_SEPARATOR . $dir;
    }
}

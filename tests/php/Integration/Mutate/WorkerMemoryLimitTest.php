<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mutate;

use Override;
use PHPUnit\Framework\TestCase;

use function array_column;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function json_decode;
use function microtime;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;

use const JSON_THROW_ON_ERROR;

/**
 * A mutant that allocates without end must hit the worker's memory_limit and
 * be scored killed, and a fresh worker must take the next mutant. The runner
 * is driven from a script so the worker can get a limit small enough to keep
 * this test cheap; `phel mutate` always uses `MutateConfig::WORKER_MEMORY_LIMIT`.
 */
final class WorkerMemoryLimitTest extends TestCase
{
    private const string TEST_MEMORY_LIMIT = '256M';

    /** Gives the memory limit, not the deadline, time to end the runaway mutant on a busy machine. */
    private const int TIMEOUT_FACTOR = 2000;

    private string $projectDir;

    private string $repoRoot;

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

    public function test_a_mutant_that_allocates_without_end_is_killed_and_a_new_worker_runs_the_next(): void
    {
        // `(+ i 1)` -> `(- i 1)` never reaches `n` and keeps a megabyte per step.
        file_put_contents($this->projectDir . '/src/app/grow.phel', <<<'PHEL'
        (ns app.grow)

        (defn blocks [n]
          (loop [acc [] i 0]
            (if (< i n)
              (recur (conj acc (php/str_repeat "x" 1048576)) (+ i 1))
              (count acc))))

        (defn twice [x]
          (* 2 x))

        PHEL);
        file_put_contents($this->projectDir . '/tests/app/grow_test.phel', <<<'PHEL'
        (ns app.grow-test
          (:require phel.test :refer [deftest is])
          (:require app.grow :as g))

        (deftest blocks-counts
          (is (= 3 (g/blocks 3))))

        (deftest twice-doubles
          (is (= 6 (g/twice 3))))

        PHEL);

        $start = microtime(true);
        $results = $this->runMutants();
        $elapsed = microtime(true) - $start;

        self::assertSame(['(+ i 1) -> (- i 1)', '(* 2 x) -> (/ 2 x)'], array_column($results, 'description'));
        [$runaway, $next] = $results;
        self::assertSame('killed', $runaway['verdict'], (string) $runaway['detail']);
        self::assertStringContainsString('the worker died', (string) $runaway['detail']);
        self::assertSame('killed', $next['verdict'], (string) $next['detail']);
        self::assertStringNotContainsString('the worker died', (string) $next['detail'], 'the replacement worker must run the tests');
        self::assertLessThan(120.0, $elapsed);
    }

    /**
     * @return list<array{description: string, verdict: string, detail: ?string, seconds: float}>
     */
    private function runMutants(): array
    {
        $script = $this->projectDir . '/run-mutants.php';
        file_put_contents($script, <<<'SCRIPT'
        <?php
        require getcwd() . '/vendor/autoload.php';

        use Phel\Mutate\Application\MutantWorker;
        use Phel\Mutate\Application\MutationRunner;
        use Phel\Mutate\Domain\MutantResult;
        use Phel\Mutate\Domain\MutateOptions;
        use Phel\Mutate\Infrastructure\Command\MutateWorkerCommand;
        use Phel\Mutate\MutateFacade;

        [, $phelBinary, $memoryLimit, $timeoutFactor] = $argv;
        \Phel\Shared\OptimizationLevel::pin(0);
        \Phel::bootstrap(getcwd());

        $facade = new MutateFacade();
        $options = new MutateOptions(paths: ['src'], mutators: ['arith']);
        $plan = $facade->plan($options);
        $mutants = $facade->generate($plan, $options);
        $facade->warm($plan);

        $command = [PHP_BINARY, $phelBinary, MutateWorkerCommand::COMMAND_NAME, '--' . MutateWorkerCommand::OPT_MEMORY_LIMIT . '=' . $memoryLimit];
        $runner = new MutationRunner(static fn(): MutantWorker => MutantWorker::spawn($command), $plan->loadOrder, $plan->testNamespaces, (float) $timeoutFactor);

        echo json_encode(array_map(static fn(MutantResult $r): array => [
            'description' => $r->mutant->description,
            'verdict' => $r->verdict->value,
            'detail' => $r->detail,
            'seconds' => $r->seconds,
        ], $runner->run($mutants)->results), JSON_THROW_ON_ERROR);
        SCRIPT);

        $stderrFile = $this->projectDir . '/stderr.txt';
        $cmd = sprintf(
            'cd %s && php -d memory_limit=-1 %s %s %s %d 2>%s',
            escapeshellarg($this->projectDir),
            escapeshellarg($script),
            escapeshellarg($this->repoRoot . '/bin/phel'),
            escapeshellarg(self::TEST_MEMORY_LIMIT),
            self::TIMEOUT_FACTOR,
            escapeshellarg($stderrFile),
        );
        exec($cmd, $output, $exitCode);
        $text = implode("\n", $output);
        $stderr = (string) @file_get_contents($stderrFile);
        self::assertSame(0, $exitCode, $text . "\n" . $stderr);

        $results = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($results, $text . "\n" . $stderr);

        /** @var list<array{description: string, verdict: string, detail: ?string, seconds: float}> $results */
        return $results;
    }
}

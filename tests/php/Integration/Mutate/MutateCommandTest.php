<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mutate;

use Override;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function json_decode;
use function ksort;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;

use const JSON_THROW_ON_ERROR;

/**
 * End-to-end `phel mutate` on a throwaway project: a well-tested function
 * yields no survivors, an under-tested one names its escaped mutants, the
 * baseline gate refuses a red suite, and a mutant that loops forever is
 * scored as a timeout by the parent instead of hanging the run.
 */
final class MutateCommandTest extends TestCase
{
    private string $projectDir;

    private string $repoRoot;

    #[Override]
    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 4);
        $this->projectDir = sys_get_temp_dir() . '/phel-mutate-' . bin2hex(random_bytes(8));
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

    public function test_a_fully_tested_function_leaves_no_survivor_and_an_untested_branch_is_named(): void
    {
        $this->writeSource(<<<'PHEL'
        (ns app.calc)

        (defn add [a b]
          (+ a b))

        (defn clamp [x lo hi]
          (cond
            (< x lo) lo
            (> x hi) hi
            :else x))
        PHEL);
        $this->writeTests(<<<'PHEL'
        (ns app.calc-test
          (:require phel.test :refer [deftest is])
          (:require app.calc :as calc))

        (deftest add-works
          (is (= 3 (calc/add 1 2)))
          (is (= 0 (calc/add 0 0))))

        (deftest clamp-middle-only
          (is (= 5 (calc/clamp 5 0 10))))
        PHEL);

        [$exitCode, $output] = $this->runPhelMutate(['--format=json', '-o', $this->projectDir . '/mutation.json']);

        self::assertSame(0, $exitCode, $output);
        $report = json_decode((string) file_get_contents($this->projectDir . '/mutation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['mutants']);
        self::assertIsArray($report['totals']);
        self::assertSame(0, $report['totals']['errors'], $output);

        $survivors = [];
        foreach ($report['mutants'] as $mutant) {
            self::assertIsArray($mutant);
            if ($mutant['verdict'] === 'survived') {
                $survivors[] = $mutant['definition'] . ' ' . $mutant['mutator'] . ' ' . $mutant['description'];
            }
        }

        // `add` is pinned by two assertions: every mutant of it dies.
        foreach ($survivors as $survivor) {
            self::assertStringStartsNotWith('add ', $survivor, 'no mutant of add may survive: ' . $survivor);
        }

        // The boundaries of `clamp` are never exercised: both flips survive.
        self::assertContains('clamp compare (< x lo) -> (<= x lo)', $survivors, $output);
        self::assertContains('clamp compare (> x hi) -> (>= x hi)', $survivors, $output);
        self::assertStringContainsString('Survived:', $output);
        self::assertStringContainsString('src/app/calc.phel:8 [compare] (< x lo) -> (<= x lo)', $output);
    }

    public function test_a_namespace_that_prints_when_it_loads_does_not_break_the_workers(): void
    {
        // The worker answers on stdout; output from loading the project used
        // to land in that stream and was read as a frame header.
        $this->writeSource("(ns app.calc)\n\n(defn add [a b]\n  (+ a b))\n\n(println \"Hello from app.calc\")\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest adds\n  (is (= 3 (calc/add 1 2))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate([]);

        self::assertSame(0, $exitCode, $output);
        self::assertStringNotContainsString('Failed to decode worker frame', $output);
        self::assertMatchesRegularExpression('/Killed: [1-9]/', $output);
    }

    public function test_a_namespace_that_ends_the_output_buffers_cannot_reach_the_frames(): void
    {
        $this->writeSource(
            "(ns app.calc)\n\n(dotimes [_ 5] (php/ob_end_flush))\n(println \"escaped\")\n\n"
            . "(defn add [a b]\n  (+ a b))\n",
        );
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest adds\n  (is (= 3 (calc/add 1 2))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate([]);

        self::assertSame(0, $exitCode, $output);
        self::assertMatchesRegularExpression('/Killed: [1-9]/', $output);
    }

    public function test_a_php_notice_in_a_worker_does_not_hang_the_run(): void
    {
        // With display_errors on, PHP writes a notice to stdout, the frame
        // stream; on PHP 8.6 the new deprecations made every run hang.
        $this->writeSource("(ns app.calc)\n\n(php/trigger_error \"loud\" php/E_USER_NOTICE)\n\n(defn add [a b]\n  (+ a b))\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest adds\n  (is (= 3 (calc/add 1 2))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate([], ['PHP_INI_SCAN_DIR=' . $this->scanDirsWith($this->displayErrorsIniDir())]);

        self::assertSame(0, $exitCode, $output);
        self::assertMatchesRegularExpression('/Killed: [1-9]/', $output);
    }

    public function test_a_passing_chatty_worker_gets_a_real_mutant_verdict(): void
    {
        $this->writeSource("(ns app.calc)\n\n(defn keep-value [x] x)\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest chatty-test\n  (php/fwrite php/STDERR (php/str_repeat \"x\" 131072))\n  (calc/keep-value 1)\n  (is true))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate(['--only=return-nil', '--timeout-factor=1', '--format=json', '-o', $this->projectDir . '/chatty.json']);

        self::assertSame(0, $exitCode, $output);
        $report = json_decode((string) file_get_contents($this->projectDir . '/chatty.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $report['mutants']);
        self::assertSame('survived', $report['mutants'][0]['verdict'], $output);
    }

    public function test_the_min_msi_gate_fails_the_run(): void
    {
        $this->writeSource("(ns app.calc)\n\n(defn add [a b]\n  (+ a b))\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest add-is-called\n  (calc/add 1 2)\n  (is true))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate(['--min-msi=100']);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('is below the required MSI 100.0%', $output);
    }

    public function test_a_red_baseline_refuses_to_mutate(): void
    {
        $this->writeSource("(ns app.calc)\n\n(defn add [a b]\n  (+ a b))\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest add-is-wrong\n  (is (= 4 (calc/add 1 2))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate([]);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('not green', $output);
    }

    public function test_an_excluded_tag_leaves_its_tests_out_of_the_baseline_and_the_mutants(): void
    {
        $this->writeSource("(ns app.calc)\n\n(defn add [a b]\n  (+ a b))\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest add-of-zeros\n  (is (= 0 (calc/add 0 0))))\n\n"
            . "(deftest ^:slow add-is-wrong\n  (is (= 4 (calc/add 1 2))))\n\n"
            . "(deftest ^:slow add-catches-the-mutant\n  (is (= 3 (calc/add 1 2))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate(['--exclude=slow', '--only=arith']);

        self::assertSame(0, $exitCode, $output);
        self::assertStringNotContainsString('not green', $output);
        self::assertStringContainsString('Survived: 1', $output);
    }

    public function test_an_excluded_tag_works_in_a_namespace_that_defines_its_own_keyword(): void
    {
        $this->writeSource(
            "(ns app.calc\n  (:refer-clojure :exclude [keyword]))\n\n"
            . "(defn keyword [a b]\n  [a b])\n\n(defn add [a b]\n  (+ a b))\n",
        );
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest add-of-zeros\n  (is (= 0 (calc/add 0 0))))\n\n"
            . "(deftest ^:slow add-catches-the-mutant\n  (is (= 3 (calc/add 1 2))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate(['--exclude=slow', '--only=arith']);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('Survived: 1', $output);
    }

    public function test_a_baseline_where_every_test_is_excluded_refuses_to_mutate(): void
    {
        $this->writeSource("(ns app.calc)\n\n(defn add [a b]\n  (+ a b))\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest ^:slow add-works\n  (is (= 3 (calc/add 1 2))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate(['--exclude=slow']);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('No test ran in the unmutated suite', $output);
        self::assertStringContainsString('excluded tags: slow', $output);
        self::assertStringNotContainsString('Survived:', $output);
    }

    public function test_a_mutant_that_never_terminates_is_a_timeout_not_a_hang(): void
    {
        // `(> n 0)` mutated to `(>= n 0)` still terminates; the arithmetic
        // mutant `(- n 1)` -> `(+ n 1)` never does. Only `arith` runs, so the
        // run has exactly one such mutant and finishes.
        $this->writeSource(
            "(ns app.loop)\n\n(defn countdown [n]\n  (if (> n 0)\n    (recur (- n 1))\n    :done))\n",
        );
        $this->writeTests(
            "(ns app.loop-test\n  (:require phel.test :refer [deftest is])\n  (:require app.loop :as l))\n\n"
            . "(deftest counts-down\n  (is (= :done (l/countdown 3))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate(['--only=arith', '--timeout-factor=1']);

        self::assertSame(0, $exitCode, $output);
        self::assertMatchesRegularExpression('/Timeouts: 1|Killed: 1/', $output);
        self::assertStringContainsString('Survived: 0', $output);
    }

    public function test_workers_share_the_mutants_and_the_verdicts_are_the_same_as_on_one(): void
    {
        $this->writeSource(<<<'PHEL'
        (ns app.calc)

        (defn add [a b]
          (+ a b))

        (defn clamp [x lo hi]
          (cond
            (< x lo) lo
            (> x hi) hi
            :else x))
        PHEL);
        $this->writeTests(<<<'PHEL'
        (ns app.calc-test
          (:require phel.test :refer [deftest is])
          (:require app.calc :as calc))

        (deftest add-works
          (is (= 3 (calc/add 1 2)))
          (is (= 0 (calc/add 0 0))))

        (deftest clamp-middle-only
          (is (= 5 (calc/clamp 5 0 10))))
        PHEL);

        [$serialExit, $serial] = $this->runPhelMutate(['--format=json', '-o', $this->projectDir . '/one.json']);
        [$parallelExit, $parallel] = $this->runPhelMutate(['--parallel=3', '--format=json', '-o', $this->projectDir . '/three.json']);

        self::assertSame(0, $serialExit, $serial);
        self::assertSame(0, $parallelExit, $parallel);
        self::assertStringContainsString('on 3 worker(s)', $parallel);
        self::assertSame(
            $this->verdictsOf($this->projectDir . '/one.json'),
            $this->verdictsOf($this->projectDir . '/three.json'),
            'the pool must not change a single verdict',
        );
    }

    public function test_with_a_coverage_driver_a_definition_no_test_reaches_is_not_covered_and_runs_nothing(): void
    {
        $this->writeSource("(ns app.calc)\n\n(defn add [a b]\n  (+ a b))\n\n(defn lonely [x]\n  (* x 2))\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest add-works\n  (is (= 3 (calc/add 1 2)))\n  (is (= 0 (calc/add 0 0))))\n",
        );

        [$exitCode, $output] = $this->runPhelMutate(['--format=json', '-o', $this->projectDir . '/cov.json'], ['XDEBUG_MODE=coverage']);

        self::assertSame(0, $exitCode, $output);
        $report = json_decode((string) file_get_contents($this->projectDir . '/cov.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        if (($report['coverage'] ?? '') === '') {
            self::markTestSkipped('No coverage driver (pcov, or xdebug in coverage mode) in the worker; attribution is unproven here.');
        }

        self::assertIsArray($report['mutants']);
        $byDefinition = [];
        foreach ($report['mutants'] as $mutant) {
            self::assertIsArray($mutant);
            $byDefinition[$mutant['definition']][$mutant['verdict']] = ($byDefinition[$mutant['definition']][$mutant['verdict']] ?? 0) + 1;
        }

        self::assertArrayNotHasKey('survived', $byDefinition['add'] ?? [], 'add is fully tested: ' . $output);
        self::assertArrayNotHasKey('not-covered', $byDefinition['add'] ?? [], 'add is reached by a test: ' . $output);
        self::assertSame(['not-covered'], array_keys($byDefinition['lonely'] ?? []), 'no test reaches lonely: ' . $output);
        self::assertStringContainsString('Not covered by any test:', $output);
        self::assertStringContainsString('Coverage: ', $output);
    }

    public function test_changed_mutates_only_the_files_git_reports(): void
    {
        $this->writeSource("(ns app.calc)\n\n(defn add [a b]\n  (+ a b))\n");
        $this->writeSource("(ns app.other)\n\n(defn twice [x]\n  (* 2 x))\n");
        $this->writeTests(
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc)\n  (:require app.other :as o))\n\n"
            . "(deftest add-works\n  (is (= 3 (calc/add 1 2))))\n\n(deftest twice-works\n  (is (= 4 (o/twice 2))))\n",
        );
        $this->git('init -q');
        $this->git('add -A');
        $this->git('commit -q -m init');
        $this->writeSource("(ns app.other)\n\n(defn twice [x]\n  (+ x x))\n");

        [$exitCode, $output] = $this->runPhelMutate(['--changed', '--format=json', '-o', $this->projectDir . '/changed.json']);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('Mutating 1 file(s)', $output);
        $report = json_decode((string) file_get_contents($this->projectDir . '/changed.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['mutants']);
        foreach ($report['mutants'] as $mutant) {
            self::assertIsArray($mutant);
            self::assertSame('twice', $mutant['definition'], 'only the changed file is mutated');
        }
    }

    public function test_changed_rejects_an_option_ref_without_creating_a_file(): void
    {
        $this->git('init -q');
        $this->git('add -A');
        $this->git('commit -q -m init');
        $injectedOutput = $this->projectDir . '/injected.diff';

        [$exitCode, $output] = $this->runPhelMutate(['--changed=--output=' . $injectedOutput]);

        self::assertFileDoesNotExist($injectedOutput);
        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString('invalid ref', $output);
    }

    public function test_the_optimization_level_in_the_config_does_not_change_the_verdicts(): void
    {
        $this->writeSource(<<<'PHEL'
        (ns app.price)

        (defn shipping [total]
          (if (> total 100) 0 5))
        PHEL);
        $this->writeTests(<<<'PHEL'
        (ns app.price-test
          (:require app.price :refer [shipping])
          (:require phel.test :refer [deftest is]))

        (deftest big-orders-ship-free
          (is (= 0 (shipping 200)))
          (is (= 5 (shipping 20))))
        PHEL);

        $verdicts = [];
        foreach ([0, 2] as $level) {
            file_put_contents(
                $this->projectDir . '/phel-config.php',
                "<?php\nreturn new \\Phel\\Config\\PhelConfig()\n"
                . "    ->withSrcDirs(['src'])->withTestDirs(['tests'])->withVendorDir('')\n"
                . sprintf("    ->withOptimizationLevel(%d);\n", $level),
            );
            $json = sprintf('%s/level-%d.json', $this->projectDir, $level);

            [$exitCode, $output] = $this->runPhelMutate(['--format=json', '-o', $json]);

            self::assertSame(0, $exitCode, $output);
            $verdicts[$level] = $this->verdictsOf($json);
        }

        // At level 2 the test namespace used to inline `shipping`, so no
        // mutant of it was ever called and every one survived (#3396).
        self::assertContains('killed', $verdicts[2]);
        self::assertSame($verdicts[0], $verdicts[2]);
    }

    /**
     * @return array<string, string> mutant id => verdict
     */
    private function verdictsOf(string $jsonPath): array
    {
        $report = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['mutants']);

        $verdicts = [];
        foreach ($report['mutants'] as $mutant) {
            self::assertIsArray($mutant);
            $verdicts[$mutant['file'] . ':' . $mutant['line'] . ' ' . $mutant['mutator'] . ' ' . $mutant['description']] = $mutant['verdict'];
        }

        ksort($verdicts);

        return $verdicts;
    }

    /**
     * An ini scan dir that turns display_errors on for every PHP process,
     * workers included, as a PHP without a php.ini does.
     */
    /**
     * An empty element keeps PHP's compiled-in scan dir, where CI images load
     * extensions such as phar; naming only the new dir would drop them.
     */
    private function scanDirsWith(string $dir): string
    {
        $current = getenv('PHP_INI_SCAN_DIR');

        return ($current === false ? '' : $current) . PATH_SEPARATOR . $dir;
    }

    private function displayErrorsIniDir(): string
    {
        $dir = $this->projectDir . '/ini';
        mkdir($dir);
        file_put_contents($dir . '/display.ini', "display_errors=1\nerror_reporting=E_ALL\n");

        return $dir;
    }

    private function git(string $arguments): void
    {
        exec(sprintf(
            'cd %s && GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null git -c user.email=t@t -c user.name=t -c commit.gpgsign=false %s 2>&1',
            escapeshellarg($this->projectDir),
            $arguments,
        ), $output, $status);
        self::assertSame(0, $status, 'git ' . $arguments . ': ' . implode("\n", $output));
    }

    private function writeSource(string $phel): void
    {
        file_put_contents($this->projectDir . '/src/app/' . $this->fileNameFor($phel), $phel . "\n");
    }

    private function writeTests(string $phel): void
    {
        file_put_contents($this->projectDir . '/tests/app/' . $this->fileNameFor($phel), $phel . "\n");
    }

    /**
     * `(ns app.calc-test ...)` lives in `calc_test.phel`, `(ns app.loop)` in `loop.phel`.
     */
    private function fileNameFor(string $phel): string
    {
        if (preg_match('/^\(ns app\.([a-z-]+)/', $phel, $m) !== 1) {
            self::fail('fixture source must start with (ns app.<name>');
        }

        return str_replace('-', '_', $m[1]) . '.phel';
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $env       `NAME=value` pairs exported to the subprocess
     *
     * @return array{0: int, 1: string}
     */
    private function runPhelMutate(array $arguments, array $env = []): array
    {
        $args = '';
        foreach ($arguments as $argument) {
            $args .= ' ' . escapeshellarg($argument);
        }

        $cmd = 'cd ' . escapeshellarg($this->projectDir)
            . ' && ' . ($env === [] ? '' : implode(' ', $env) . ' ')
            . 'php ' . escapeshellarg($this->repoRoot . '/bin/phel')
            . ' mutate' . $args . ' 2>&1';

        exec($cmd, $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}

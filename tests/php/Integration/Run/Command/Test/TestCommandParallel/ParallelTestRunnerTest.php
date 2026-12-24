<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandParallel;

use Phel;
use Phel\Config\PhelConfig;
use Phel\Run\Application\Test\FrameKey;
use Phel\Run\Application\Test\LoadOrderResolver;
use Phel\Run\RunFacade;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\Process\WorkerFrame;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_find;
use function dirname;
use function extension_loaded;
use function file_put_contents;
use function fopen;
use function fwrite;
use function rewind;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const PHP_BINARY;

final class ParallelTestRunnerTest extends TestCase
{
    /**
     * End-to-end: spawn `./bin/phel test --parallel=2 tests/phel/walk.phel`
     * and assert (a) the parallel-mode summary marker is in the captured
     * output and (b) the run exits 0. Exercises the full stack: spawn
     * workers, dispatch frames, ordered flush, aggregated last-failed.
     */
    public function test_runs_namespaces_in_parallel_workers(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=2', 'tests/phel/walk.phel'],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertStringContainsString('worker(s).', $stdout);
        self::assertMatchesRegularExpression('/Passed:\s*[1-9]\d*/', $stdout);
        self::assertMatchesRegularExpression('/Failed:\s*0/', $stdout);
        self::assertMatchesRegularExpression('/Error:\s*0/', $stdout);
    }

    /**
     * Each worker is long-lived and handles many namespaces across frames,
     * reusing a dependency it evaluated for an earlier frame instead of
     * re-evaluating it. Feed 2 workers several namespaces so a worker
     * processes multiple frames, and assert every test still resolves and
     * passes (Error: 0) — a regression guard for the per-worker dependency
     * dedup: dropping a still-needed def would surface as a resolve error
     * in a later frame.
     */
    public function test_worker_reuses_dependencies_across_frames_without_dropping_defs(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            [
                'test', '--parallel=2',
                'tests/phel/walk.phel',
                'tests/phel/test-framework.phel',
                'tests/phel/reporter-diff.phel',
                'tests/phel/reporters.phel',
            ],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertMatchesRegularExpression('/Failed:\s*0/', $stdout);
        self::assertMatchesRegularExpression('/Error:\s*0/', $stdout);
        self::assertMatchesRegularExpression('/Ran \d+ namespace\(s\) across 2 worker\(s\)/', $stdout);
    }

    /**
     * The parent starts the `--timeout` clock of a new worker at `ready`.
     */
    public function test_a_worker_says_once_that_the_library_is_loaded(): void
    {
        $project = $this->projectRoot();
        Phel::bootstrap($project);
        $namespaces = new RunFacade()->getDependenciesFromPaths([$project . '/tests/phel/walk.phel']);
        $target = array_find($namespaces, static fn(NamespaceInformation $info): bool => $info->getNamespace() === 'phel-test.walk');
        self::assertNotNull($target);
        $request = WorkerFrame::encode([
            FrameKey::INDEX => 0,
            FrameKey::NS => $target->getNamespace(),
            FrameKey::FILE => $target->getFile(),
            FrameKey::OPTIONS => '{:reporters []}',
            FrameKey::LOAD_ORDER => new LoadOrderResolver($namespaces)->loadOrderFor($target),
        ]);

        self::assertSame(
            [[FrameKey::TYPE_READY, null], [FrameKey::TYPE_RESULT, true], [FrameKey::TYPE_RESULT, true]],
            $this->workerAnswers($request . $request),
        );
    }

    /**
     * Compile errors show where the notice is sent: loading the library is not
     * over when one of its files fails, and is over before a project file does.
     */
    public function test_a_worker_takes_only_the_library_for_its_start(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'phel-broken-') . '.phel';
        file_put_contents($file, "(ns broken)\n(no-such-function)\n");
        $requests = '';
        foreach (['phel.broken', 'app.broken'] as $index => $ns) {
            $requests .= WorkerFrame::encode([
                FrameKey::INDEX => $index,
                FrameKey::NS => $ns,
                FrameKey::FILE => $file,
                FrameKey::OPTIONS => '{:reporters []}',
                FrameKey::LOAD_ORDER => [['ns' => $ns, 'file' => $file]],
            ]);
        }

        try {
            self::assertSame(
                [[FrameKey::TYPE_RESULT, false], [FrameKey::TYPE_READY, null], [FrameKey::TYPE_RESULT, false]],
                $this->workerAnswers($requests),
            );
        } finally {
            unlink($file);
            unlink(substr($file, 0, -strlen('.phel')));
        }
    }

    /**
     * Every namespace of such a project looks like one of the library.
     */
    public function test_a_worker_reports_its_start_for_a_project_named_like_the_library(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'phel-own-') . '.phel';
        file_put_contents($file, "(ns phel.own.app-test\n  (:require phel.test :refer [deftest is]))\n(deftest passes (is true))\n");
        Phel::bootstrap($this->projectRoot());
        $namespaces = new RunFacade()->getDependenciesFromPaths([$file]);
        $target = array_find($namespaces, static fn(NamespaceInformation $info): bool => $info->getNamespace() === 'phel.own.app-test');
        self::assertNotNull($target);

        try {
            self::assertSame(
                [[FrameKey::TYPE_READY, null], [FrameKey::TYPE_RESULT, true]],
                $this->workerAnswers(WorkerFrame::encode([
                    FrameKey::INDEX => 0,
                    FrameKey::NS => $target->getNamespace(),
                    FrameKey::FILE => $target->getFile(),
                    FrameKey::OPTIONS => '{:reporters []}',
                    FrameKey::LOAD_ORDER => new LoadOrderResolver($namespaces)->loadOrderFor($target),
                ])),
            );
        } finally {
            unlink($file);
            unlink(substr($file, 0, -strlen('.phel')));
        }
    }

    /**
     * `--parallel=auto` resolves through CpuCountDetector and otherwise
     * follows the same pipeline; smoke-test that the resolved flow is
     * the same as an explicit worker count.
     */
    public function test_auto_worker_count_runs_to_completion(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=auto', 'tests/phel/walk.phel'],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertStringContainsString('worker(s).', $stdout);
    }

    /**
     * `--parallel=1` collapses back to the serial path; assert the
     * parallel-mode summary marker is absent so we don't accidentally
     * fan out when the user explicitly asks for serial.
     */
    public function test_parallel_one_falls_back_to_serial(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=1', 'tests/phel/walk.phel'],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertStringNotContainsString('worker(s).', $stdout);
    }

    /**
     * Sanity: the pre-run header announces the worker count and the
     * footer reports wall time. Stable feedback users can grep in CI.
     */
    public function test_emits_pre_run_header_and_wall_time_footer(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=2', 'tests/phel/walk.phel', 'tests/phel/reporters.phel'],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertMatchesRegularExpression(
            '/Running \d+ namespace\(s\) across 2 parallel worker\(s\)\.{3}/',
            $stdout,
        );
        self::assertMatchesRegularExpression(
            '/Ran \d+ namespace\(s\) across 2 worker\(s\) in \d+\.\d{2}s\./',
            $stdout,
        );
    }

    /**
     * `--parallel=2 --reporter=tap` auto-disables parallel mode (TAP
     * needs a monotonic test counter). Verify (a) success exit, (b)
     * parallel marker absent, (c) `-v` surfaces the reason.
     */
    public function test_tap_reporter_auto_disables_parallel_with_verbose_hint(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=2', '--reporter=tap', '-v', 'tests/phel/walk.phel'],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertStringNotContainsString('parallel worker(s)', $stdout);
        self::assertStringContainsString('Ignoring --parallel', $stdout);
        self::assertStringContainsString('TAP reporter', $stdout);
    }

    public function test_rejects_invalid_parallel_value(): void
    {
        $project = $this->projectRoot();

        [$status, $combined] = $this->runPhel(
            ['test', '--parallel=banana', 'tests/phel/walk.phel'],
            $project,
        );

        self::assertSame(2, $status, 'expected invocation error exit, combined was: ' . $combined);
        self::assertStringContainsString('--parallel must be an integer >= 1, "auto", or "max"', $combined);
    }

    /**
     * `--parallel=max` skips CpuCountDetector::DEFAULT_CAP so power
     * users can recruit every core. Verify it runs to completion and
     * reports a worker count >= 1 in the footer.
     */
    public function test_max_worker_count_uses_uncapped_detection(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=max', 'tests/phel/walk.phel'],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertMatchesRegularExpression('/Ran \d+ namespace\(s\) across \d+ worker\(s\)/', $stdout);
    }

    /**
     * Live progress + aggregate summary is the on-screen view users
     * actually look at. Lock in the wire shape so the UX can't silently
     * regress: progress bar percentage marker + Passed/Failed/Error/Total
     * block.
     */
    public function test_emits_progress_bar_and_aggregate_summary_block(): void
    {
        $project = $this->projectRoot();

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=2', 'tests/phel/walk.phel'],
            $project,
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertMatchesRegularExpression('/\[=+\]\s*100%/', $stdout, 'progress bar should reach 100%');
        self::assertMatchesRegularExpression('/Passed:\s+\d+/', $stdout);
        self::assertMatchesRegularExpression('/Failed:\s+0/', $stdout);
        self::assertMatchesRegularExpression('/Total:\s+\d+/', $stdout);
    }

    /**
     * With OPcache available, workers are spawned with a shared on-disk file
     * cache so worker N reuses what worker 1 compiled. Assert the deterministic,
     * portable proof that the wiring ran: the run exits 0 and the
     * `opcache-workers` cache dir is prepared before any worker spawns
     * (`RunFactory::resolveOpcacheWorkerFlags` is its only creator — a serial
     * run never makes it).
     *
     * We deliberately do NOT assert that `.bin` opcode files land there:
     * file_cache persistence is not portably observable — several CI runners
     * ship an OPcache build whose `file_cache` silently writes nothing, which
     * reds the suite while the feature works fine. The flag wiring is covered
     * deterministically by the unit tests (`OpcacheWorkerFlagsTest`,
     * `TestWorkerHandleTest`).
     */
    public function test_parallel_run_prepares_shared_opcache_file_cache(): void
    {
        if (!extension_loaded('Zend OPcache')) {
            self::markTestSkipped('Zend OPcache is not loaded; worker file cache is intentionally skipped.');
        }

        [$status, $stdout] = $this->runPhel(
            ['test', '--parallel=2', 'tests/phel/walk.phel'],
            $this->projectRoot(),
        );

        self::assertSame(0, $status, 'expected success exit, stdout was: ' . $stdout);
        self::assertDirectoryExists(
            $this->workerOpcodeCacheDir(),
            'parallel run must prepare the shared opcache-workers cache dir before spawning workers',
        );
    }

    private function workerOpcodeCacheDir(): string
    {
        return PhelConfig::defaultTempDir() . '/opcache-workers';
    }

    /**
     * @param list<string> $args
     *
     * @return array{int, string}
     */
    private function runPhel(array $args, string $cwd): array
    {
        $process = Subprocess::run([PHP_BINARY, $cwd . '/bin/phel', ...$args], $cwd, '');

        return [$process->exitCode, $process->stdout . $process->stderr];
    }

    /**
     * @return list<array{string, bool|null}> the type of every frame a worker sent, and its verdict
     */
    private function workerAnswers(string $requests): array
    {
        $project = $this->projectRoot();
        $worker = Subprocess::run([PHP_BINARY, $project . '/bin/phel', '_test-worker'], $project, stdin: $requests);

        $answers = [];
        $frames = fopen('php://memory', 'r+');
        fwrite($frames, $worker->stdout);
        rewind($frames);
        while (($frame = WorkerFrame::readBlocking($frames)) !== null) {
            $answers[] = [$frame[FrameKey::TYPE], $frame[FrameKey::OK] ?? null];
        }

        self::assertNotSame([], $answers, $worker->stdout . $worker->stderr);

        return $answers;
    }

    private function projectRoot(): string
    {
        return dirname(__DIR__, 7);
    }
}

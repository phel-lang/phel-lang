<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Run\Domain\Test\TestCommandOptions;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\Process\WorkerFrame;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Output\OutputInterface;

use function array_unique;
use function array_values;
use function count;
use function dirname;
use function file_put_contents;
use function implode;
use function is_dir;
use function is_string;
use function max;
use function min;
use function mkdir;
use function sprintf;
use function stream_select;

/**
 * Drives a pool of {@see TestWorkerHandle} subprocesses, dispatching one
 * namespace per work frame, buffering each worker's captured output, and
 * flushing it in original namespace-discovery order so the on-screen view
 * stays deterministic across runs. Namespaces start longest first, from the
 * times of the last run, but never before one they require ({@see TestTimings}).
 *
 * Concurrency primitive: blocking {@see stream_select} over worker stdout
 * and stderr with a generous timeout ({@see self::SELECT_TIMEOUT_MICROS}).
 * No threads, no pcntl, no shared memory. Parent and workers exchange
 * length-prefixed JSON frames ({@see WorkerFrame}).
 *
 * @internal
 */
final readonly class ParallelTestOrchestrator
{
    /**
     * Tight enough that an idle pool wakes up snappily when a worker
     * crashes; loose enough that we don't burn CPU on syscall churn
     * while every worker is busy.
     */
    private const int SELECT_TIMEOUT_MICROS = 100_000;

    /**
     * @param list<string> $opcacheFlags `-d` flags so every worker shares one
     *                                   OPcache file cache; empty when OPcache
     *                                   is unavailable
     */
    public function __construct(
        private string $phpBinary,
        private string $phelBinary,
        private array $opcacheFlags = [],
        private TestTimings $timings = new TestTimings(''),
    ) {}

    /**
     * @param list<NamespaceInformation> $namespaces     the ones to run
     * @param list<NamespaceInformation> $loadable       those and every one they require
     * @param array<string, mixed>       $options
     * @param int|null                   $timeoutSeconds per namespace; null runs without a limit
     */
    public function run(array $namespaces, array $loadable, array $options, int $workerCount, OutputInterface $output, ?int $timeoutSeconds = null): ParallelRunOutcome
    {
        $total = count($namespaces);
        $effectiveWorkerCount = min(max(1, $workerCount), $total);
        $optionsPhel = $this->preparePhelOptionsForWorker($options);
        $loadOrders = new LoadOrderResolver($loadable);
        $testOptions = TestCommandOptions::fromArray($options);
        $progress = $testOptions->ownsStdout() ? StandardError::of($output) : $output;

        $progress->writeln(sprintf(
            'Running %d namespace(s) across %d parallel worker(s)...',
            $total,
            $effectiveWorkerCount,
        ));

        $workers = $this->spawnWorkers($effectiveWorkerCount);
        $measuredTimes = new MeasuredTimes($testOptions->runsEveryTest(), $testOptions->failsFast());
        $buffer = new OrderedResultBuffer($total, $progress, $measuredTimes);

        $startedAt = microtime(true);
        try {
            $recoveredByRetry = $this->runDispatchLoop(
                $workers,
                $namespaces,
                $this->startOrder($namespaces, $loadable),
                $loadOrders,
                $optionsPhel,
                $buffer,
                $timeoutSeconds,
            );
        } finally {
            foreach ($workers as $worker) {
                $worker->terminate();
            }
        }

        $buffer->finishProgress();
        $this->persistLastFailed($options, $buffer->allFailedTests());
        if (!$testOptions->repeatsTests()) {
            $this->timings->record($measuredTimes);
        }

        $this->printSummary($progress, $buffer->totals(), $total, $effectiveWorkerCount, microtime(true) - $startedAt, $recoveredByRetry);
        $progress->write($buffer->slowestTests()->report($testOptions->slowestLimit()), false, OutputInterface::OUTPUT_RAW);
        if ($testOptions->hasReporter('junit-xml')) {
            $this->writeJunitXml($output, $testOptions->junitOutput(), $buffer->junitXml());
        }

        if ($testOptions->hasReporter('github')) {
            GithubStepSummary::append($buffer->totals());
        }

        return new ParallelRunOutcome($buffer->overallOk(), $buffer->anyFocused(), $buffer->totals()->total);
    }

    /**
     * Ordered with the namespaces that hold no test, since one of them can be
     * the link through which a test namespace requires another.
     *
     * @param list<NamespaceInformation> $namespaces
     * @param list<NamespaceInformation> $loadable
     *
     * @return list<int> indexes into `$namespaces`
     */
    private function startOrder(array $namespaces, array $loadable): array
    {
        $indexes = [];
        foreach ($namespaces as $index => $info) {
            $indexes[$info->getNamespace()] = $index;
        }

        $order = [];
        foreach ($this->timings->longestFirst($loadable) as $position) {
            $index = $indexes[$loadable[$position]->getNamespace()] ?? null;
            if ($index !== null) {
                $order[] = $index;
            }
        }

        return $order;
    }

    private function printSummary(
        OutputInterface $output,
        Counts $totals,
        int $namespacesRun,
        int $workerCount,
        float $wallSeconds,
        int $recoveredByRetry,
    ): void {
        $output->writeln('');
        $output->writeln(sprintf('Passed:  %d', $totals->pass));
        $output->writeln(sprintf('Failed:  %d', $totals->failed));
        $output->writeln(sprintf('Error:   %d', $totals->error));
        if ($totals->skipped > 0) {
            $output->writeln(sprintf('Skipped: %d', $totals->skipped));
        }

        $output->writeln(sprintf('Total:   %d', $totals->total));
        if ($recoveredByRetry > 0) {
            $output->writeln(sprintf('Retried: %d namespace(s) after a transient worker error', $recoveredByRetry));
        }

        $output->writeln('');
        $output->writeln(sprintf(
            'Ran %d namespace(s) across %d worker(s) in %.2fs.',
            $namespacesRun,
            $workerCount,
            $wallSeconds,
        ));
    }

    private function writeJunitXml(OutputInterface $output, ?string $path, string $xml): void
    {
        if ($path === null) {
            $output->writeln($xml, OutputInterface::OUTPUT_RAW);
            return;
        }

        JunitOutput::write($path, $xml);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function preparePhelOptionsForWorker(array $options): string
    {
        // Workers must not race on the shared last-failed.txt or `-o` file;
        // the parent writes both once all workers finish.
        $options[TestCommandOptions::LAST_FAILED_FILE] = null;
        $options[TestCommandOptions::JUNIT_OUTPUT] = null;

        return TestCommandOptions::fromArray($options)->asPhelHashMap();
    }

    /**
     * @return list<TestWorkerHandle>
     */
    private function spawnWorkers(int $count): array
    {
        $workers = [];
        for ($i = 0; $i < $count; ++$i) {
            $workers[] = TestWorkerHandle::spawn($this->phpBinary, $this->phelBinary, $this->opcacheFlags);
        }

        return $workers;
    }

    /**
     * @param array<int, TestWorkerHandle> $workers
     * @param list<NamespaceInformation>   $namespaces
     * @param list<int>                    $queue      indexes into `$namespaces`, in the order to start them
     *
     * @return int how many namespaces a retry rescued
     */
    private function runDispatchLoop(
        array &$workers,
        array $namespaces,
        array $queue,
        LoadOrderResolver $loadOrders,
        string $optionsPhel,
        OrderedResultBuffer $buffer,
        ?int $timeoutSeconds,
    ): int {
        $total = count($namespaces);
        $nextToDispatch = 0;
        $budget = new RetryBudget($total);

        foreach ($workers as $worker) {
            if ($nextToDispatch >= $total) {
                break;
            }

            $this->dispatch($worker, $namespaces[$queue[$nextToDispatch]], $queue[$nextToDispatch], $loadOrders, $optionsPhel, $timeoutSeconds);
            ++$nextToDispatch;
        }

        while (!$buffer->isComplete()) {
            foreach ($workers as $worker) {
                $worker->drainStderr();
            }

            $busyByStream = $this->mapBusyWorkersByStream($workers);
            if ($busyByStream === []) {
                return $budget->recoveredCount();
            }

            foreach ($this->waitForReadyWorkers($busyByStream) as $worker) {
                $result = $this->consumeWorker($worker);
                if (!$result instanceof WorkerResult) {
                    continue;
                }

                // The worker, not the namespace, is what failed here; re-run
                // it on a FRESH worker, since this one's process may be left
                // in a bad state.
                if ($budget->allows($result)) {
                    $budget->consume($result->index);
                    $worker = $this->replaceWithFreshWorker($workers, $worker);
                    $this->dispatch($worker, $namespaces[$result->index], $result->index, $loadOrders, $optionsPhel, $timeoutSeconds);
                    continue;
                }

                $budget->recordFinal($result);
                $buffer->record($result);

                if ($nextToDispatch < $total) {
                    if ($result->isRetryable()) {
                        $worker = $this->replaceWithFreshWorker($workers, $worker);
                    }

                    $this->dispatch($worker, $namespaces[$queue[$nextToDispatch]], $queue[$nextToDispatch], $loadOrders, $optionsPhel, $timeoutSeconds);
                    ++$nextToDispatch;
                }
            }

            if ($timeoutSeconds === null) {
                continue;
            }

            foreach ($this->timedOutWorkers($workers, $timeoutSeconds) as $worker) {
                $buffer->record(WorkerResult::fromTimeout(
                    (int) $worker->assignedIndex(),
                    $worker->assignedNamespace() ?? '<unknown>',
                    $timeoutSeconds,
                    $worker->lastStartedTest(),
                ));
                $worker->clearAssignment();
                $worker = $this->replaceWithFreshWorker($workers, $worker);

                if ($nextToDispatch < $total) {
                    $this->dispatch($worker, $namespaces[$queue[$nextToDispatch]], $queue[$nextToDispatch], $loadOrders, $optionsPhel, $timeoutSeconds);
                    ++$nextToDispatch;
                }
            }
        }

        return $budget->recoveredCount();
    }

    /**
     * Stream-resource id → worker. Lets us route a `stream_select` wake
     * straight to the worker that produced data instead of iterating the
     * whole pool.
     *
     * @param array<int, TestWorkerHandle> $workers
     *
     * @return array<int, TestWorkerHandle>
     */
    private function mapBusyWorkersByStream(array $workers): array
    {
        $map = [];
        foreach ($workers as $worker) {
            if ($worker->isIdle()) {
                continue;
            }

            $map[(int) $worker->stdoutHandle()] = $worker;
        }

        return $map;
    }

    /**
     * Block on `stream_select` until at least one of the busy workers
     * has data ready (or the timeout fires). Returns the workers whose
     * stdout is ready, in the order their streams came back.
     *
     * Stderr is in the set too, so the loop wakes to drain it. On macOS a
     * worker blocked on a full stderr pipe refills it a few hundred bytes at
     * a time, and draining only once per timeout left it stuck (#3378).
     *
     * @param array<int, TestWorkerHandle> $busyByStream
     *
     * @return list<TestWorkerHandle>
     */
    private function waitForReadyWorkers(array $busyByStream): array
    {
        $reads = [];
        foreach ($busyByStream as $worker) {
            $reads[] = $worker->stdoutHandle();
            $stderr = $worker->openStderrHandle();
            if ($stderr !== null) {
                $reads[] = $stderr;
            }
        }

        $writes = null;
        $exceptions = null;
        $ready = @stream_select($reads, $writes, $exceptions, 0, self::SELECT_TIMEOUT_MICROS);
        if ($ready === false || $ready === 0) {
            // No data; let callers re-evaluate liveness on the next loop.
            return array_values($busyByStream);
        }

        $out = [];
        foreach ($reads as $stream) {
            $key = (int) $stream;
            if (isset($busyByStream[$key])) {
                $out[] = $busyByStream[$key];
            }
        }

        return $out;
    }

    /**
     * Drain a worker that became readable. Returns the decoded result — which
     * the caller records or retries — or null when no full frame is ready yet.
     */
    private function consumeWorker(TestWorkerHandle $worker): ?WorkerResult
    {
        $frame = $this->readResultFrame($worker);
        if ($frame === null && !$worker->isAlive()) {
            // The last frame can land between the read and the exit.
            $frame = $this->readResultFrame($worker);
        }

        if ($frame !== null) {
            $worker->clearAssignment();
            return WorkerResult::fromFrame($frame);
        }

        if ($worker->isAlive() && !$worker->hasCorruptStdout()) {
            return null;
        }

        $index = $worker->assignedIndex();
        $result = $index === null
            ? null
            : WorkerResult::fromCrash(
                $index,
                $worker->assignedNamespace() ?? '<unknown>',
                $worker->crashReport(),
                $worker->exitStatus(),
            );
        $worker->clearAssignment();
        return $result;
    }

    /**
     * A result can arrive in the same read as the notice before it, and the
     * stream then never becomes readable again, so read on past the notice.
     *
     * @return array<string, mixed>|null
     */
    private function readResultFrame(TestWorkerHandle $worker): ?array
    {
        $frame = $worker->tryReadFrame();
        if (($frame[FrameKey::TYPE] ?? null) !== FrameKey::TYPE_READY) {
            return $frame;
        }

        $worker->markReady();

        return $worker->tryReadFrame();
    }

    /**
     * Busy workers whose namespace has run past the limit. The test name is
     * read before the worker is stopped, since stopping removes its file.
     *
     * @param array<int, TestWorkerHandle> $workers
     *
     * @return list<TestWorkerHandle>
     */
    private function timedOutWorkers(array $workers, int $timeoutSeconds): array
    {
        $out = [];
        foreach ($workers as $worker) {
            if (!$worker->isIdle() && $worker->busySeconds() >= $timeoutSeconds) {
                $out[] = $worker;
            }
        }

        return $out;
    }

    /**
     * Terminate a (possibly wedged) worker and swap a fresh one into its pool
     * slot, so a retried namespace runs in a clean process.
     *
     * @param array<int, TestWorkerHandle> $workers
     */
    private function replaceWithFreshWorker(array &$workers, TestWorkerHandle $old): TestWorkerHandle
    {
        $old->terminate();
        $fresh = TestWorkerHandle::spawn($this->phpBinary, $this->phelBinary, $this->opcacheFlags);

        // Never drop the fresh handle: a worker missing from the pool is never
        // polled or terminated, which would hang the dispatch loop and leak it.
        $key = array_search($old, $workers, true);
        if ($key === false) {
            $workers[] = $fresh;
        } else {
            $workers[$key] = $fresh;
        }

        return $fresh;
    }

    private function dispatch(
        TestWorkerHandle $worker,
        NamespaceInformation $info,
        int $index,
        LoadOrderResolver $loadOrders,
        string $optionsPhel,
        ?int $timeoutSeconds,
    ): void {
        $frame = WorkerFrame::encode([
            FrameKey::INDEX => $index,
            FrameKey::NS => $info->getNamespace(),
            FrameKey::FILE => $info->getFile(),
            FrameKey::OPTIONS => $optionsPhel,
            FrameKey::LOAD_ORDER => $loadOrders->loadOrderFor($info),
            FrameKey::PROGRESS_FILE => $timeoutSeconds === null ? '' : $worker->resetProgressFile(),
            FrameKey::JUNIT_FILE => $worker->junitFile(),
        ]);
        $worker->assign($index, $info->getNamespace(), $frame);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $failed
     */
    private function persistLastFailed(array $options, array $failed): void
    {
        $path = $options[TestCommandOptions::LAST_FAILED_FILE] ?? null;
        if (!is_string($path) || $path === '') {
            return;
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $unique = array_values(array_unique($failed));
        @file_put_contents($path, implode("\n", $unique));
    }
}

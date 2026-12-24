<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel\Run\Application\Test\FrameKey;
use Phel\Run\Application\Test\LoadOrderResolver;
use Phel\Run\Application\Test\WorkerOutcome;
use Phel\Run\Application\Test\WorkRequest;
use Phel\Run\RunFacade;
use Phel\Shared\CompileOptions;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Printer\Printer;
use Phel\Shared\Process\WorkerFrame;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function fclose;
use function file_get_contents;
use function fopen;
use function fwrite;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function microtime;
use function ob_get_clean;
use function ob_start;
use function putenv;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Hidden subcommand: parallel-test worker. One process per pool slot,
 * lives for the whole test run, processes one namespace per work frame.
 *
 * Wire format: {@see WorkerFrame} (length-prefixed JSON).
 *
 *   parent -> worker (one per namespace):
 *     {"index": 17, "ns": "phel.http.test",
 *      "file": "/abs/path/...", "options": "{:filter nil ...}",
 *      "load-order": [{"ns": "phel.core", "file": "..."}, ...]}
 *
 * The parent resolves every namespace's dependency closure once and ships
 * it as `load-order`; the worker only evaluates entries it has not seen,
 * and never runs a dependency walk of its own (#3203).
 *
 *   worker -> parent (once, when the library is loaded):
 *     {"type": "ready"}
 *   worker -> parent (one per work frame):
 *     {"index": 17, "ns": "...", "ok": true,
 *      "output": "...captured stdout...",
 *      "failed-tests": [...], "slowest-tests": [...],
 *      "outcome": "verdict", "junit-xml": "<?xml ...>", "seconds": 0.42}
 *
 * `outcome` says whether the namespace or the worker is what failed, so
 * the parent retries only what a fresh worker can answer differently.
 *
 * Worker exits 0 when stdin closes (parent closes the pipe on shutdown).
 *
 * @method RunFacade getFacade()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: RunFacade::class)]
final class TestWorkerCommand extends Command
{
    use ServiceResolverAwareTrait;

    public const string COMMAND_NAME = '_test-worker';

    /** @var array<string, true> Dependency files already evaluated by this long-lived worker. */
    private array $preloadedFiles = [];

    private bool $isReady = false;

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Internal: parallel test worker. Not for direct use.')
            ->setHidden(true);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stdin = fopen('php://stdin', 'rb');
        $stdout = fopen('php://stdout', 'wb');
        if ($stdin === false || $stdout === false) {
            return self::FAILURE;
        }

        // The `github` reporter appends the run summary to the file this
        // variable names; a worker only ever sees one namespace, so the parent
        // writes the totals once (`GithubStepSummary`) and the workers must not.
        putenv('GITHUB_STEP_SUMMARY');

        try {
            // No bootstrap load here on purpose: every work frame carries the
            // ordered load list (phel.core, the bundled phel.* modules, the
            // namespace's requires), and the worker evaluates each file once.
            // The REPL-style `loadPhelNamespaces()` used before walked the whole
            // project tree from cwd on every worker start, and eight of those
            // walks racing in the kernel cost more than the tests (#3203).
            while (true) {
                $frame = WorkerFrame::readBlocking($stdin);
                if ($frame === null) {
                    return self::SUCCESS;
                }

                fwrite($stdout, WorkerFrame::encode($this->handleWork($frame, $stdout)));
            }
        } finally {
            @fclose($stdin);
            @fclose($stdout);
        }
    }

    /**
     * @param array<string, mixed> $frame
     * @param resource             $stdout
     *
     * @return array<string, mixed>
     */
    private function handleWork(array $frame, $stdout): array
    {
        $request = WorkRequest::fromFrame($frame);
        $ownsJunitFile = $request->junitFile === '';
        $junitFile = $ownsJunitFile ? (string) tempnam(sys_get_temp_dir(), 'phel-junit-') : $request->junitFile;

        ob_start();
        try {
            $this->preloadDependencies($request, $stdout);
            // What a file prints while it loads is no test output: a serial run
            // hides it, too. A PHP warning stays, since stderr of a worker is
            // only shown when it dies. A file can have closed the buffer.
            if (preg_match('/^(PHP )?(Warning|Notice|Deprecated): /m', (string) ob_get_contents()) === 0 && ob_get_level() > 0) {
                ob_clean();
            }
            $startedAt = microtime(true);
            $resultJson = $this->runTestsForNamespace($request, $junitFile);
            $seconds = microtime(true) - $startedAt;
            $captured = (string) ob_get_clean();

            return $request->baseResponse()
                + $this->parseResult($resultJson, $captured)
                + [
                    FrameKey::JUNIT_XML => (string) @file_get_contents($junitFile),
                    FrameKey::SECONDS => $seconds,
                ];
        } catch (CompilerException $compilerException) {
            // A file that does not compile fails the same way on every
            // worker; report it as a failed namespace, not a retryable
            // worker error, so the orchestrator does not spawn fresh
            // workers only to hit it twice more.
            $captured = (string) ob_get_clean();

            return $request->baseResponse() + [
                FrameKey::OK => false,
                FrameKey::OUTPUT => $captured . "\n"
                    . sprintf('<error>Failed to compile %s: %s</error>', $request->ns, $compilerException->getMessage())
                    . "\n",
                FrameKey::FAILED_TESTS => [],
                FrameKey::OUTCOME => WorkerOutcome::CompileError->value,
            ];
        } catch (Throwable $throwable) {
            $captured = (string) ob_get_clean();

            return $request->baseResponse() + [
                FrameKey::OK => false,
                FrameKey::OUTPUT => $captured . "\n"
                    . sprintf('<error>Failed running %s: %s</error>', $request->ns, $throwable->getMessage())
                    . "\n",
                FrameKey::FAILED_TESTS => [],
                FrameKey::OUTCOME => WorkerOutcome::WorkerError->value,
            ];
        } finally {
            if ($ownsJunitFile) {
                @unlink($junitFile);
            }
        }
    }

    /**
     * Evaluate, in the parent's order, every file of the request's load
     * order this worker has not evaluated yet. The worker is long-lived,
     * so each file is evaluated once across all frames.
     *
     * The first frame also loads the library, which comes before the files
     * that use it; the worker says when it gets past that.
     *
     * @param resource $stdout
     */
    private function preloadDependencies(WorkRequest $request, $stdout): void
    {
        foreach ($request->loadOrder as ['ns' => $ns, 'file' => $file]) {
            if (!LoadOrderResolver::isBundled($ns)) {
                $this->reportReady($stdout);
            }

            if (isset($this->preloadedFiles[$file])) {
                continue;
            }

            // Once per file, never again: under a PHAR, re-evaluating a
            // precompiled bundled primary re-nulls its forward-declared defs (#2672).
            $this->getFacade()->evalFile($this->getFacade()->getNamespaceFromFile($file));
            $this->preloadedFiles[$file] = true;
        }

        // A project can name its own namespaces `phel.*` too.
        $this->reportReady($stdout);
    }

    /**
     * @param resource $stdout
     */
    private function reportReady($stdout): void
    {
        if (!$this->isReady) {
            $this->isReady = true;
            fwrite($stdout, WorkerFrame::encode([FrameKey::TYPE => FrameKey::TYPE_READY]));
        }
    }

    /**
     * The `junit-xml` reporter writes its document to `$junitFile` instead of
     * the parent's `-o` file or stdout, so the parent can join every
     * namespace's suites into one document (#3627). The slowest tests go back
     * as data for the same reason: only the parent sees every namespace.
     *
     * The form runs in the namespace that was loaded last, which can have
     * excluded or redefined any core name, so it qualifies every one.
     */
    private function runTestsForNamespace(WorkRequest $request, string $junitFile): mixed
    {
        $phelCode = sprintf(
            '(let [options %s] (phel.test/set-junit-output! %s) %s '
            . '(phel.json/encode {"ok" (phel.test/successful?) '
            . '"failed-tests" (phel.test/get-failed-tests) '
            . '"slowest-tests" (phel.test/get-slowest-tests (phel.core/or (:slowest options) 0)) '
            . '"focused" (phel.test/focused-run?) '
            . '"counts" (:counts (phel.test/get-stats))}))',
            $request->options,
            Printer::readable()->print($junitFile),
            $this->runTestsForm($request),
        );

        return $this->getFacade()->eval(
            $phelCode,
            new CompileOptions()->setIsEnabledSourceMaps(false),
        );
    }

    /**
     * With a progress file, every test writes its name there as it starts, so
     * a parent that times the namespace out can say which test hung. The
     * hook a test file installed itself still runs.
     */
    private function runTestsForm(WorkRequest $request): string
    {
        $runTests = sprintf(
            "(phel.test/run-tests (phel.core/assoc (phel.core/dissoc options :slowest) :keep-slowest (:slowest options)) '%s)",
            $request->ns,
        );
        if ($request->progressFile === '') {
            return $runTests;
        }

        return sprintf(
            '(let [previous phel.test/*event-hook*] '
            . '(phel.core/binding [phel.test/*event-hook* (fn [event] '
            . '(phel.core/when (phel.core/= :begin-test (:type event)) (php/file_put_contents %s (:test-name event))) '
            . '(phel.core/when previous (previous event)))] %s))',
            Printer::readable()->print($request->progressFile),
            $runTests,
        );
    }

    /**
     * @return array{ok: bool, output: string, failed-tests: list<string>, slowest-tests: mixed, focused: bool, counts: array<string, int>, outcome: string}
     */
    private function parseResult(mixed $resultJson, string $captured): array
    {
        $parsed = is_string($resultJson) ? json_decode($resultJson, true) : null;
        $ok = is_array($parsed) && (bool) ($parsed['ok'] ?? false);

        return [
            FrameKey::OK => $ok,
            FrameKey::OUTPUT => $captured,
            FrameKey::FAILED_TESTS => $this->extractFailedTests($parsed),
            FrameKey::SLOWEST_TESTS => is_array($parsed) ? ($parsed['slowest-tests'] ?? []) : [],
            FrameKey::FOCUSED => is_array($parsed) && (bool) ($parsed['focused'] ?? false),
            FrameKey::COUNTS => $this->extractCounts($parsed),
            FrameKey::OUTCOME => WorkerOutcome::Verdict->value,
        ];
    }

    /**
     * @return list<string>
     */
    private function extractFailedTests(mixed $parsed): array
    {
        if (!is_array($parsed) || !isset($parsed['failed-tests']) || !is_array($parsed['failed-tests'])) {
            return [];
        }

        $out = [];
        foreach ($parsed['failed-tests'] as $name) {
            if (is_string($name)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    private function extractCounts(mixed $parsed): array
    {
        if (!is_array($parsed) || !isset($parsed['counts']) || !is_array($parsed['counts'])) {
            return [];
        }

        $out = [];
        foreach ($parsed['counts'] as $key => $value) {
            if (is_string($key) && (is_int($value) || is_numeric($value))) {
                $out[$key] = (int) $value;
            }
        }

        return $out;
    }
}

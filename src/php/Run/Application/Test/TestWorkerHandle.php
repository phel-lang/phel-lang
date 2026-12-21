<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Shared\Process\WorkerFrame;
use RuntimeException;

use function fclose;
use function feof;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function fwrite;
use function implode;
use function is_resource;
use function microtime;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function sprintf;
use function stream_set_blocking;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function usleep;

/**
 * One live worker subprocess. Owns the proc_open resource and its
 * stdin/stdout/stderr pipes. The orchestrator drives many of these
 * via {@see stream_select}; this class exposes minimal primitives so
 * the polling logic stays in one place.
 *
 * @internal
 */
final class TestWorkerHandle
{
    private const int CRASH_REPORT_TAIL_BYTES = 16_384;

    /** @var closed-resource|resource */
    private readonly mixed $stdin;

    /** @var closed-resource|resource */
    private readonly mixed $stdout;

    /** @var closed-resource|resource */
    private readonly mixed $stderr;

    private string $readBuffer = '';

    private ?int $assignedIndex = null;

    private ?string $assignedNamespace = null;

    private float $assignedAt = 0.0;

    /** Where the worker writes the name of each test as it starts; see {@see FrameKey::PROGRESS_FILE}. */
    private ?string $progressFile = null;

    private ?string $junitFile = null;

    /** Captured on first sight: `proc_get_status()` reports the exit code only once. */
    private ?string $exitStatus = null;

    private string $stderrTail = '';

    /** Stdout carried bytes that are not a frame; the stream cannot be read again. */
    private bool $corruptStdout = false;

    /**
     * @param closed-resource|resource $process
     * @param array<int, resource>     $pipes
     */
    public function __construct(private readonly mixed $process, array $pipes)
    {
        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];

        stream_set_blocking($this->stdout, false);
        stream_set_blocking($this->stderr, false);
    }

    /**
     * @param list<string> $opcacheFlags `-d` flags spliced before the script so
     *                                   the pool shares one OPcache file cache
     */
    public static function spawn(string $phpBinary, string $phelBinary, array $opcacheFlags = []): self
    {
        $cmd = self::buildCommand($phpBinary, $phelBinary, $opcacheFlags);

        $pipes = [];
        $process = @proc_open(
            $cmd,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Failed to spawn Phel test worker.');
        }

        return new self($process, $pipes);
    }

    /**
     * @param list<string> $opcacheFlags
     *
     * @return list<string>
     */
    public static function buildCommand(string $phpBinary, string $phelBinary, array $opcacheFlags): array
    {
        return [$phpBinary, ...$opcacheFlags, $phelBinary, '_test-worker'];
    }

    /**
     * @return resource
     */
    public function stdoutHandle()
    {
        return $this->stdout;
    }

    /**
     * Null once the worker closed stderr: a pipe at EOF stays readable, and
     * selecting on it would spin the dispatch loop.
     *
     * @return resource|null
     */
    public function openStderrHandle()
    {
        /** @psalm-suppress PossiblyInvalidArgument */
        if (!is_resource($this->stderr) || feof($this->stderr)) {
            return null;
        }

        return $this->stderr;
    }

    public function isIdle(): bool
    {
        return $this->assignedIndex === null;
    }

    public function isAlive(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }

        $status = @proc_get_status($this->process);
        if (!$status['running'] && $this->exitStatus === null) {
            $this->exitStatus = $status['signaled']
                ? sprintf('killed by signal %d', $status['termsig'])
                : sprintf('exit code %d', $status['exitcode']);
        }

        return $status['running'];
    }

    public function exitStatus(): string
    {
        if ($this->exitStatus !== null) {
            return $this->exitStatus;
        }

        return $this->corruptStdout ? 'wrote output outside the frame protocol' : 'exit status unknown';
    }

    public function hasCorruptStdout(): bool
    {
        return $this->corruptStdout;
    }

    /**
     * What the worker left on its pipes. A PHP fatal error goes to stdout, so
     * the unframed stdout matters as much as stderr.
     */
    public function crashReport(): string
    {
        $this->pumpReadBuffer();
        $this->drainStderr();

        $parts = [];
        $stdout = trim(substr($this->readBuffer, -self::CRASH_REPORT_TAIL_BYTES));
        if ($stdout !== '') {
            $parts[] = 'stdout: ' . $stdout;
        }

        $stderr = trim($this->stderrTail);
        if ($stderr !== '') {
            $parts[] = 'stderr: ' . $stderr;
        }

        return implode("\n", $parts);
    }

    public function assign(int $index, string $namespace, string $frame): void
    {
        $this->assignedIndex = $index;
        $this->assignedNamespace = $namespace;
        $this->assignedAt = microtime(true);
        $this->writeAll($frame);
    }

    /**
     * Restarts the clock once the namespace is loaded and its tests begin. The
     * first namespace of a worker also loads the library, and which one that
     * is depends on the start order, so loading must not eat into the limit.
     */
    public function markLoaded(): void
    {
        $this->assignedAt = microtime(true);
    }

    /**
     * Seconds the current namespace has been loading or, once loaded, running
     * its tests; 0 when idle.
     */
    public function busySeconds(): float
    {
        return $this->assignedIndex === null ? 0.0 : microtime(true) - $this->assignedAt;
    }

    /**
     * A fresh, empty progress file for the next namespace, created on first use.
     */
    public function resetProgressFile(): string
    {
        $this->progressFile ??= $this->tempFile('phel-test-progress-');
        if ($this->progressFile === null) {
            return '';
        }

        @file_put_contents($this->progressFile, '');

        return $this->progressFile;
    }

    /**
     * Where the worker writes its JUnit report. The parent owns it, since a
     * worker stopped mid-namespace never reaches its own cleanup. '' lets the
     * worker pick its own file.
     */
    public function junitFile(): string
    {
        $this->junitFile ??= $this->tempFile('phel-junit-');

        return $this->junitFile ?? '';
    }

    /**
     * The test the worker last reported starting, or '' when none did.
     */
    public function lastStartedTest(): string
    {
        if ($this->progressFile === null) {
            return '';
        }

        return trim((string) @file_get_contents($this->progressFile));
    }

    public function assignedIndex(): ?int
    {
        return $this->assignedIndex;
    }

    public function assignedNamespace(): ?string
    {
        return $this->assignedNamespace;
    }

    public function clearAssignment(): void
    {
        $this->assignedIndex = null;
        $this->assignedNamespace = null;
    }

    /**
     * Try to read one complete frame off the worker stdout. Returns null
     * if a full frame is not yet buffered.
     *
     * @return array<string, mixed>|null
     */
    public function tryReadFrame(): ?array
    {
        $this->pumpReadBuffer();

        return $this->extractFrame();
    }

    /**
     * Called on every dispatch pass: a worker that fills the stderr pipe
     * blocks on its next write and never answers.
     */
    public function drainStderr(): void
    {
        while (true) {
            /** @psalm-suppress PossiblyInvalidArgument */
            $chunk = @fread($this->stderr, 8192);
            if ($chunk === false || $chunk === '') {
                return;
            }

            $this->stderrTail = substr($this->stderrTail . $chunk, -self::CRASH_REPORT_TAIL_BYTES);
        }
    }

    public function closeStdin(): void
    {
        if (is_resource($this->stdin)) {
            /** @psalm-suppress InaccessibleProperty */
            @fclose($this->stdin);
        }
    }

    public function terminate(): void
    {
        $this->closeStdin();

        if (is_resource($this->process)) {
            $deadline = microtime(true) + 0.2;
            while (microtime(true) < $deadline) {
                $status = @proc_get_status($this->process);
                if (!$status['running']) {
                    break;
                }

                usleep(10_000);
            }

            $status = @proc_get_status($this->process);
            if ($status['running']) {
                @proc_terminate($this->process);
                $deadline = microtime(true) + 0.2;
                while ($this->isAlive() && microtime(true) < $deadline) {
                    usleep(10_000);
                }

                if ($this->isAlive()) {
                    @proc_terminate($this->process, 9);
                }
            }

            @proc_close($this->process);
        }

        foreach ([$this->stdout, $this->stderr] as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }

        foreach ([$this->progressFile, $this->junitFile] as $file) {
            if ($file !== null) {
                @unlink($file);
            }
        }

        $this->progressFile = null;
        $this->junitFile = null;
    }

    private function tempFile(string $prefix): ?string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);

        return $path === false ? null : $path;
    }

    private function pumpReadBuffer(): void
    {
        /** @psalm-suppress PossiblyInvalidArgument */
        $chunk = @fread($this->stdout, 65_536);
        if ($chunk === false || $chunk === '') {
            return;
        }

        $this->readBuffer .= $chunk;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractFrame(): ?array
    {
        $headerSize = WorkerFrame::headerSize();
        if ($this->corruptStdout || strlen($this->readBuffer) < $headerSize) {
            return null;
        }

        if (preg_match(sprintf('/^[0-9a-f]{%d}\n/', $headerSize - 1), $this->readBuffer) !== 1) {
            $this->corruptStdout = true;
            return null;
        }

        $length = (int) hexdec(substr($this->readBuffer, 0, $headerSize - 1));
        $total = $headerSize + $length;
        if (strlen($this->readBuffer) < $total) {
            return null;
        }

        try {
            $frame = WorkerFrame::decodeBody(substr($this->readBuffer, $headerSize, $length));
        } catch (RuntimeException) {
            // Keep the bytes: they are what the crash report shows.
            $this->corruptStdout = true;
            return null;
        }

        $this->readBuffer = substr($this->readBuffer, $total);

        return $frame;
    }

    private function writeAll(string $data): void
    {
        while ($data !== '') {
            /** @psalm-suppress PossiblyInvalidArgument */
            $written = @fwrite($this->stdin, $data);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Failed to write to worker stdin.');
            }

            $data = substr($data, $written);
        }
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Process;

use Phel\Shared\Process\WorkerStreams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function stream_select;
use function stream_set_blocking;

use const PHP_BINARY;
use const PHP_OS_FAMILY;

final class WorkerStreamsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function osFamilies(): iterable
    {
        yield 'this one' => [PHP_OS_FAMILY];
        // PHP has sockets everywhere, so what Windows gets is tested everywhere.
        yield 'Windows' => ['Windows'];
    }

    #[DataProvider('osFamilies')]
    public function test_a_parent_can_wait_for_a_worker_and_never_blocks_on_an_empty_stream(string $osFamily): void
    {
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', 'while (($line = fgets(STDIN)) !== false) { fwrite(STDOUT, "got " . $line); } fwrite(STDERR, "bye");'],
            WorkerStreams::descriptors($osFamily),
            $streams,
        );
        self::assertIsResource($process);
        [$stdin, $stdout, $stderr] = $streams;
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);

        $startedAt = hrtime(true);
        self::assertSame('', (string) fread($stderr, 8192));
        self::assertLessThan(10e9, hrtime(true) - $startedAt, 'a Windows pipe blocks for 32 s here');

        fwrite($stdin, "one\n");
        $ready = [$stdout, $stderr];
        $none = null;
        self::assertSame(1, stream_select($ready, $none, $none, 30));
        self::assertSame([$stdout], $ready);
        self::assertSame("got one\n", fread($stdout, 8192));

        // Closing its stdin is how the parent ends a worker.
        fclose($stdin);
        stream_set_blocking($stderr, true);
        self::assertSame('bye', stream_get_contents($stderr));
        self::assertSame(0, proc_close($process));
    }
}

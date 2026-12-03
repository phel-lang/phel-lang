<?php

declare(strict_types=1);

namespace PhelTest\Integration\Fiber;

use PHPUnit\Framework\TestCase;
use RuntimeException;

use function dirname;
use function fclose;
use function is_resource;
use function microtime;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function stream_get_contents;
use function stream_set_blocking;
use function usleep;

/**
 * An unbounded deref hangs when it regresses, so it runs in a child process
 * that the test kills after a deadline.
 */
final class PromiseDeliveredByAmpFutureTest extends TestCase
{
    private const float DEADLINE_SECONDS = 20.0;

    public function test_an_unbounded_deref_sees_a_delivery_from_an_amp_future(): void
    {
        $output = $this->runWithDeadline(<<<'PHP'
            use Phel\Fiber\Domain\Promise;
            use Phel\Fiber\Domain\Scheduler;

            $promise = new Promise(new Scheduler());
            \Amp\async(static fn() => $promise->deliver('delivered'));
            echo $promise->deref();
            PHP);

        self::assertSame('delivered', $output);
    }

    public function test_a_fiber_future_sees_a_delivery_from_an_amp_future(): void
    {
        $output = $this->runWithDeadline(<<<'PHP'
            use Phel\Fiber\Domain\Future;
            use Phel\Fiber\Domain\Promise;
            use Phel\Fiber\Domain\Scheduler;

            $scheduler = new Scheduler();
            $future = new Future($scheduler, static function () use ($scheduler): mixed {
                $promise = new Promise($scheduler);
                \Amp\async(static fn() => $promise->deliver('delivered'));

                return $promise->deref();
            });
            echo $future->deref();
            PHP);

        self::assertSame('delivered', $output);
    }

    private function runWithDeadline(string $body): string
    {
        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        $script = "require '" . $autoload . "';\n" . $body;
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('proc_open failed');
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        do {
            // Read while waiting: a child that fills a pipe would block and look hung.
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $running = proc_get_status($process)['running'];
            if ($running && microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                self::fail('deref did not return within ' . self::DEADLINE_SECONDS . ' seconds');
            }

            if ($running) {
                usleep(10_000);
            }
        } while ($running);

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame('', $stderr);

        return $stdout;
    }
}

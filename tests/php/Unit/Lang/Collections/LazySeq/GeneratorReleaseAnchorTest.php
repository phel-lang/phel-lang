<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use ArrayObject;
use Fiber;
use Generator;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\GeneratorReleaseAnchor;
use Phel\Lang\Collections\LazySeq\LazySeq;
use PhelTest\Support\Subprocess;
use PhelTest\Unit\Lang\Collections\ModuloHasher;
use PhelTest\Unit\Lang\Collections\SimpleEqualizer;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use function count;
use function dirname;
use function gc_collect_cycles;
use function in_array;
use function ini_get;
use function memory_get_usage;
use function method_exists;

final class GeneratorReleaseAnchorTest extends TestCase
{
    use LazySeqReleaseFixtures;

    private ModuloHasher $hasher;

    private SimpleEqualizer $equalizer;

    protected function setUp(): void
    {
        $this->hasher = new ModuloHasher();
        $this->equalizer = new SimpleEqualizer();
    }

    /**
     * An unread generator seq keeps its generator, which holds the seq it reads
     * from. Without release anchors this crashed between 20,000 and 40,000
     * levels, and between 5,000 and 10,000 inside a fiber.
     */
    #[RunInSeparateProcess]
    public function test_nested_unread_take_wrappers_are_released(): void
    {
        $log = new ArrayObject();
        $seq = $this->nestedUnread(100_000, 'take', $log);

        $this->assertFalse($seq->isRealized());

        unset($seq);

        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_nested_unread_drop_wrappers_are_released(): void
    {
        $log = new ArrayObject();
        $seq = $this->nestedUnread(100_000, 'drop', $log);

        unset($seq);

        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_nested_unread_take_wrappers_are_released_inside_a_fiber(): void
    {
        $log = new ArrayObject();
        $fiber = new Fiber(function () use ($log): void {
            $seq = $this->nestedUnread(100_000, 'take', $log);
            unset($seq);
        });

        $fiber->start();

        $this->assertTrue($fiber->isTerminated());
        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_nested_unread_drop_wrappers_are_released_inside_a_fiber(): void
    {
        $log = new ArrayObject();
        $fiber = new Fiber(function () use ($log): void {
            $seq = $this->nestedUnread(100_000, 'drop', $log);
            unset($seq);
        });

        $fiber->start();

        $this->assertTrue($fiber->isTerminated());
        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_nested_unread_takes_over_unrealized_maps_are_released(): void
    {
        // Guards the mixed nest; `LazySeq`'s own release queue already cuts it without anchors.
        $log = new ArrayObject();
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, $log, $this->marker($log)));
        for ($i = 0; $i < 100_000; ++$i) {
            $mapped = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->mapInc($seq));
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, $mapped));
        }

        unset($mapped, $seq);

        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_a_seq_inside_a_released_unread_nest_still_reads_in_full(): void
    {
        $log = new ArrayObject();
        $seq = $this->nestedUnread(1_000, 'take', $log);
        $kept = $seq;
        for ($i = 0; $i < 100_000; ++$i) {
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, $seq));
        }

        unset($seq);

        $this->assertSame([], $log->getArrayCopy());
        $this->assertSame([0, 1, 2, 3, 4], $kept->toArray());
    }

    #[RunInSeparateProcess]
    public function test_releasing_an_unread_nest_gives_its_memory_back(): void
    {
        // The first nest grows PHP's object table, which never shrinks.
        $this->nestedUnread(100_000, 'drop', new ArrayObject());
        $before = memory_get_usage();

        $seq = $this->nestedUnread(100_000, 'drop', new ArrayObject());
        $built = memory_get_usage();
        unset($seq);

        $this->assertGreaterThan($before + 10_000_000, $built);
        $this->assertLessThan($before + 100_000, memory_get_usage());
    }

    #[RunInSeparateProcess]
    public function test_every_error_from_releasing_an_unread_nest_is_chained(): void
    {
        $log = new ArrayObject();
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, $log, $this->marker($log)));
        for ($i = 0; $i < 100_000; ++$i) {
            $bomb = in_array($i, [10_000, 50_000, 90_000], true) ? $this->bomb('boom ' . $i) : null;
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, $seq, $bomb));
        }

        unset($bomb);
        $messages = [];
        try {
            unset($seq);
        } catch (RuntimeException $runtimeException) {
            for ($error = $runtimeException; $error instanceof Throwable; $error = $error->getPrevious()) {
                $messages[] = $error->getMessage();
            }
        }

        $this->assertSame(['boom 90000', 'boom 50000', 'boom 10000'], $messages);
        $this->assertSame(['released'], $log->getArrayCopy());

        $later = new ArrayObject();
        $again = $this->nestedUnread(100_000, 'take', $later);
        unset($again);

        $this->assertSame(['released'], $later->getArrayCopy());
    }

    /**
     * A fiber dropped while suspended mid-release leaves part of the nest
     * queued. The next anchor built frees it, and an error from that drain
     * waits for the next release instead of failing the build.
     */
    #[RunInSeparateProcess]
    public function test_a_nest_left_by_a_fiber_dropped_mid_release_is_freed_by_the_next_build(): void
    {
        $log = new ArrayObject();
        $fiberLog = new ArrayObject();
        $fiber = new Fiber(function () use ($log, $fiberLog): void {
            $suspending = $this->suspendOnRelease($fiberLog);
            $suspending->current();

            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, $log, $this->marker($log)));
            for ($i = 0; $i < 100_000; ++$i) {
                $held = match ($i) {
                    10_000 => $this->bomb('deferred'),
                    50_000 => $suspending,
                    default => null,
                };
                $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, $seq, $held));
            }

            unset($held, $suspending, $seq);
        });
        $fiber->start();
        $this->assertSame(['suspended'], $fiberLog->getArrayCopy());

        $fiber = null;
        $this->assertSame([], $log->getArrayCopy());

        $built = [];
        for ($i = 0; $i < 200; ++$i) {
            $built[] = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(1, [1]));
        }

        $this->assertSame(['released'], $log->getArrayCopy());

        try {
            unset($built);
            $this->fail('The deferred error was lost.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('deferred', $runtimeException->getMessage());
        }
    }

    #[RunInSeparateProcess]
    public function test_a_deep_unread_nest_in_a_garbage_cycle_is_collected(): void
    {
        $log = new ArrayObject();
        $loop = new ArrayObject();
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, $log, $this->marker($log)));
        for ($i = 0; $i < 100_000; ++$i) {
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, $seq, $i === 0 ? $loop : null));
        }

        $loop[] = $seq;
        unset($loop, $seq);
        gc_collect_cycles();
        // Generators kept during the collection wait for the next anchor built.
        for ($i = 0; $i < 200; ++$i) {
            ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(1, [1]));
        }

        $this->assertSame(['released'], $log->getArrayCopy());
    }

    public function test_a_deep_unread_nest_held_at_shutdown_does_not_crash(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\ChunkedSeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        use Phel\Lang\Seq;
        $seq = ChunkedSeq::fromGenerator(new Hasher(), new Equalizer(), Seq::range(0, 10, 1));
        for ($i = 0; $i < 100_000; ++$i) {
            $seq = ChunkedSeq::fromGenerator(new Hasher(), new Equalizer(), Seq::drop(1, $seq));
        }
        register_shutdown_function(static function (): void { echo 'shutdown'; });
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('shutdown', $process->stdout);
    }

    /**
     * A generator `finally` run by a main-stack drain can start a fiber. That
     * fiber drains its own releases instead of leaving them to the main drain.
     */
    #[RunInSeparateProcess]
    public function test_a_fiber_started_inside_a_main_stack_drain_frees_its_own_releases(): void
    {
        $fiberLog = new ArrayObject();
        $starter = (function () use ($fiberLog): Generator {
            try {
                yield 0;
            } finally {
                $fiber = new Fiber(function () use ($fiberLog): void {
                    $log = new ArrayObject();
                    $seq = $this->nestedUnread(100_000, 'take', $log);
                    unset($seq);
                    $fiberLog[] = $log->getArrayCopy();
                });
                $fiber->start();
            }
        })();
        $starter->current();

        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, new ArrayObject()));
        for ($i = 0; $i < 1_000; ++$i) {
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, $seq, $i === 500 ? $starter : null));
        }

        unset($starter, $seq);

        $this->assertSame([['released']], $fiberLog->getArrayCopy());
    }

    public function test_unread_seqs_dropped_in_a_nested_shutdown_function_are_freed(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\ChunkedSeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        use Phel\Lang\Seq;
        for ($i = 0; $i < 300; ++$i) {
            ChunkedSeq::fromGenerator(new Hasher(), new Equalizer(), Seq::take(1, [1]));
        }
        register_shutdown_function(static function (): void {
            register_shutdown_function(static function (): void {
                $before = memory_get_usage();
                for ($i = 0; $i < 20_000; ++$i) {
                    ChunkedSeq::fromGenerator(new Hasher(), new Equalizer(), Seq::take(1, [str_repeat('x', 4096)]));
                }
                echo memory_get_usage() - $before < 1_000_000 ? 'freed' : 'kept';
            });
        });
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('freed', $process->stdout);
    }

    public function test_an_anchored_seq_whose_first_pull_fails_names_that_error_on_later_reads(): void
    {
        $pulls = new ArrayObject();
        GeneratorReleaseAnchor::$untilAnchor = 1;
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, (static function () use ($pulls): Generator {
            $pulls[] = 'pull';
            if (count($pulls) > 0) {
                throw new RuntimeException('first pull');
            }

            yield 1;
        })());
        $this->assertInstanceOf(GeneratorReleaseAnchor::class, new ReflectionProperty(ChunkedSeq::class, 'pending')->getValue($seq));

        try {
            $seq->first();
            $this->fail('The first read did not throw.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('first pull', $runtimeException->getMessage());
        }

        foreach ([static fn(ChunkedSeq $s): mixed => $s->first(), static fn(ChunkedSeq $s): mixed => $s->toArray()] as $read) {
            try {
                $read($seq);
                $this->fail('A later read did not throw.');
            } catch (RuntimeException $runtimeException) {
                $this->assertSame('A generator-backed seq failed on an earlier read with RuntimeException: first pull', $runtimeException->getMessage());
            }
        }

        $this->assertSame(['pull'], $pulls->getArrayCopy());
    }

    public function test_cloned_unread_anchored_seq_can_read_the_generator(): void
    {
        GeneratorReleaseAnchor::$untilAnchor = 1;
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, (static function (): Generator {
            yield 10;
            yield 20;
        })(), 1);
        $copy = clone $seq;

        $this->assertSame(10, $seq->first());
        $this->assertSame(20, $copy->first());
    }

    public function test_main_release_does_not_consume_a_suspended_fibers_queue(): void
    {
        $fiberLog = new ArrayObject();
        $fiber = new Fiber(function () use ($fiberLog): void {
            $suspending = $this->suspendOnRelease($fiberLog);
            $suspending->current();

            $seq = $this->anchoredWith($this->anchoredWith($this->bomb('fiber error')), $suspending);
            unset($suspending);

            try {
                unset($seq);
            } catch (RuntimeException $runtimeException) {
                $fiberLog[] = $runtimeException->getMessage();
            }
        });

        $fiber->start();
        $this->assertSame(['suspended'], $fiberLog->getArrayCopy());

        $mainLog = new ArrayObject();
        $other = $this->anchoredWith($this->marker($mainLog));
        unset($other);
        $this->assertSame(['released'], $mainLog->getArrayCopy());
        $this->assertSame(['suspended'], $fiberLog->getArrayCopy());

        $fiber->resume();
        $this->assertSame(['suspended', 'resumed', 'released', 'fiber error'], $fiberLog->getArrayCopy());
    }

    public function test_dropping_a_fiber_reports_an_error_it_already_caught(): void
    {
        $fiberLog = new ArrayObject();
        $fiber = new Fiber(function () use ($fiberLog): void {
            $suspending = $this->suspendOnRelease($fiberLog);
            $suspending->current();

            $seq = $this->anchoredWith(
                $this->anchoredWith($suspending),
                $this->anchoredWith($this->bomb('cleanup error')),
            );
            unset($suspending);

            try {
                unset($seq);
            } catch (RuntimeException $runtimeException) {
                $fiberLog[] = $runtimeException->getMessage();
            }
        });

        $fiber->start();
        $this->assertSame(['suspended'], $fiberLog->getArrayCopy());

        unset($fiber);
        $this->assertSame(['suspended', 'released', 'cleanup error'], $fiberLog->getArrayCopy());
    }

    public function test_a_caught_error_does_not_keep_a_fibers_queue_active(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $log = new ArrayObject();
            $fiber = new Fiber(function () use ($log): void {
                $seq = $this->anchoredWith($this->bomb('first release'));
                try {
                    unset($seq);
                    $this->fail('The release did not throw.');
                } catch (RuntimeException $runtimeException) {
                    $other = $this->anchoredWith($this->marker($log));
                    unset($other);
                    $this->assertSame(['released'], $log->getArrayCopy());
                    $this->assertSame('first release', $runtimeException->getMessage());
                }
            });
            $fiber->start();
            $this->assertTrue($fiber->isTerminated());
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function test_exit_in_a_shutdown_callback_leaves_a_live_seq_readable(string $order): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\ChunkedSeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;

        final class Held { public static ChunkedSeq $seq; }
        $stop = static function (): void { exit(); };
        if ($argv[2] === 'before') {
            register_shutdown_function($stop);
        }
        Held::$seq = ChunkedSeq::fromGenerator(new Hasher(), new Equalizer(), (static function (): Generator {
            yield 1;
            yield 2;
        })());

        if ($argv[2] === 'after') {
            register_shutdown_function($stop);
        }
        ob_start(static fn (string $buffer): string => $buffer . 'first=' . Held::$seq->first() . "\n");
        echo "buffered\n";
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php', $order]);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertStringStartsWith("buffered\nfirst=", $process->stdout);
    }

    public function test_an_ordinary_generator_seq_carries_no_destructor(): void
    {
        $this->assertFalse(method_exists(ChunkedSeq::class, '__destruct'));

        $pending = new ReflectionProperty(ChunkedSeq::class, 'pending');
        $anchored = 0;
        for ($i = 0; $i < 1_000; ++$i) {
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, [1, 2, 3, 4, 5, 6]));
            if ($pending->getValue($seq) instanceof GeneratorReleaseAnchor) {
                ++$anchored;
            }
        }

        // Anchors fall at least 32 builds apart.
        $this->assertGreaterThan(0, $anchored);
        $this->assertLessThanOrEqual(32, $anchored);
    }

    /**
     * @return ChunkedSeq<int>
     */
    private function anchoredWith(mixed ...$held): ChunkedSeq
    {
        GeneratorReleaseAnchor::$untilAnchor = 1;

        return ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, (static function () use ($held): Generator {
            yield count($held);
        })(), 1);
    }

    /**
     * @param iterable<int, int> $source
     *
     * @return Generator<int, int>
     */
    private function take(int $n, iterable $source, ?object $held = null): Generator
    {
        if ($n <= 0) {
            return;
        }

        foreach ($source as $value) {
            yield $value;
            if (--$n === 0) {
                unset($held);

                return;
            }
        }
    }

    /**
     * @param iterable<int, int> $source
     *
     * @return Generator<int, int>
     */
    private function drop(int $n, iterable $source): Generator
    {
        foreach ($source as $value) {
            if ($n > 0) {
                --$n;
            } else {
                yield $value;
            }
        }
    }

    /**
     * `$depth` unread generator seqs, each a `take 5` or `drop 1` over the one
     * before, over ten ints whose generator holds a marker that logs its release.
     *
     * @param ArrayObject<int, string> $log
     *
     * @return ChunkedSeq<int|object>
     */
    private function nestedUnread(int $depth, string $op, ArrayObject $log): ChunkedSeq
    {
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, $log, $this->marker($log)));
        for ($i = 0; $i < $depth; ++$i) {
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $op === 'take' ? $this->take(5, $seq) : $this->drop(1, $seq));
        }

        return $seq;
    }
}

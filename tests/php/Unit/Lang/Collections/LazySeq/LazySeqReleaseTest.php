<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use ArrayObject;
use Fiber;
use Generator;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\GeneratorReleaseAnchor;
use Phel\Lang\Collections\LazySeq\LazySeq;
use PhelTest\Support\Subprocess;
use PhelTest\Unit\Lang\Collections\ModuloHasher;
use PhelTest\Unit\Lang\Collections\SimpleEqualizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
use function set_time_limit;

/**
 * Releasing a long lazy seq must not recurse once per link: PHP frees nested
 * objects recursively with no stack guard, so a chain of tens of thousands of
 * links (fewer in a fiber) segfaulted. Most tests run in their own process, so a
 * regression fails the test instead of killing the suite.
 */
final class LazySeqReleaseTest extends TestCase
{
    private ModuloHasher $hasher;

    private SimpleEqualizer $equalizer;

    protected function setUp(): void
    {
        $this->hasher = new ModuloHasher();
        $this->equalizer = new SimpleEqualizer();
    }

    #[RunInSeparateProcess]
    public function test_a_walked_generator_seq_is_released(): void
    {
        $log = new ArrayObject();
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(300_000, $log));

        $this->assertSame(300_000, $this->walk($seq));

        unset($seq);

        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_a_walked_generator_seq_is_released_inside_a_fiber(): void
    {
        $log = new ArrayObject();
        $fiber = new Fiber(function () use ($log): int {
            $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(100_000, $log));
            $count = $this->walk($seq);
            unset($seq);

            return $count;
        });

        $fiber->start();

        $this->assertSame(100_000, $fiber->getReturn());
        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_a_long_chain_whose_last_link_failed_is_released(): void
    {
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $log = new ArrayObject();
        $marker = $this->marker($log);
        $seq = new LazySeq($hasher, $equalizer, static function () use ($marker): never {
            throw new RuntimeException('boom ' . $marker::class);
        });
        for ($i = 299_999; $i > 0; --$i) {
            $next = $seq;
            $seq = new LazySeq($hasher, $equalizer, static fn(): Cons => new Cons($hasher, $equalizer, $i, $next));
        }

        unset($next, $marker);

        for ($round = 0; $round < 2; ++$round) {
            try {
                $this->walk($seq);
                $this->fail('the last link throws');
            } catch (RuntimeException $runtimeException) {
                $this->assertStringStartsWith('boom', $runtimeException->getMessage());
            }
        }

        unset($seq, $runtimeException);

        $this->assertSame(['released'], $log->getArrayCopy());
    }

    /**
     * The error's trace holds the seq as an argument of `walk()`, and with
     * `$inError` the error holds it too. Keeping the error would make the
     * chain a cycle, kept alive until the collector frees it recursively.
     */
    #[RunInSeparateProcess]
    #[DataProvider('failedGeneratorSeqs')]
    public function test_a_long_generator_seq_whose_last_element_failed_is_released(string $class, bool $inError): void
    {
        $log = new ArrayObject();
        $holder = new ArrayObject();
        $seq = $class::fromGenerator($this->hasher, $this->equalizer, $this->intsThenThrow(300_000, $this->marker($log), $inError ? $holder : null));
        $holder['seq'] = $seq;

        for ($round = 0; $round < 2; ++$round) {
            try {
                $this->walk($seq);
                $this->fail('the last element throws');
            } catch (RuntimeException) {
            }
        }

        unset($seq, $holder);

        $this->assertSame(['released'], $log->getArrayCopy());
        gc_collect_cycles();
    }

    /**
     * @return iterable<string, array{class-string, bool}>
     */
    public static function failedGeneratorSeqs(): iterable
    {
        yield 'lazy seq' => [LazySeq::class, false];
        yield 'lazy seq, held by its error' => [LazySeq::class, true];
        yield 'chunked seq' => [ChunkedSeq::class, false];
        yield 'chunked seq, held by its error' => [ChunkedSeq::class, true];
    }

    #[RunInSeparateProcess]
    public function test_a_walked_chunked_seq_is_released(): void
    {
        $log = new ArrayObject();
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(3_000_000, $log));

        $this->assertSame(3_000_000, $this->walk($seq));

        unset($seq);

        $this->assertSame(['released'], $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_a_long_cons_chain_onto_a_chunked_seq_is_released(): void
    {
        $seq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(0, 99), 32);
        for ($i = 0; $i < 1_000_000; ++$i) {
            $seq = $seq->cons($i);
        }

        $this->assertInstanceOf(Cons::class, $seq);
        $this->assertSame(999_999, $seq->first());

        unset($seq);
    }

    #[RunInSeparateProcess]
    public function test_a_tail_stays_readable_after_its_head_is_released(): void
    {
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(200_000, new ArrayObject()));
        $this->walk($seq);

        $tail = $seq;
        for ($i = 0; $i < 100_000; ++$i) {
            $tail = $tail->cdr();
        }

        unset($seq);

        $this->assertInstanceOf(LazySeq::class, $tail);
        $this->assertSame(100_000, $tail->first());
        $this->assertSame(100_000, $this->walk($tail));
    }

    #[RunInSeparateProcess]
    public function test_nested_unrealized_maps_are_released(): void
    {
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, new ArrayObject()));
        for ($i = 0; $i < 100_000; ++$i) {
            $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->mapInc($seq));
        }

        $this->assertFalse($seq->isRealized());

        unset($seq);

        $this->addToAssertionCount(1);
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

    /**
     * A shutdown function registered by another runs after the first shutdown
     * mark, which then registers itself again, so seqs dropped there are freed.
     */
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

    public function test_exit_in_a_shutdown_callback_leaves_a_live_seq_readable(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\ChunkedSeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;

        final class Held { public static ChunkedSeq $seq; }
        Held::$seq = ChunkedSeq::fromGenerator(new Hasher(), new Equalizer(), (static function (): Generator {
            yield 1;
            yield 2;
        })());

        register_shutdown_function(static function (): void { exit(); });
        ob_start(static fn (string $buffer): string => $buffer . 'first=' . Held::$seq->first() . "\n");
        echo "buffered\n";
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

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

    #[RunInSeparateProcess]
    public function test_chained_meta_copies_of_an_unread_seq_are_released(): void
    {
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, new ArrayObject()));
        for ($i = 0; $i < 100_000; ++$i) {
            $seq = $seq->withMeta(null);
        }

        // Unread: reading would detach every copy from the one before it.
        $this->assertFalse($seq->isRealized());

        unset($seq);

        $this->addToAssertionCount(1);
    }

    /**
     * A destructor that throws halfway down the chain surfaces its exception,
     * and the release still frees the links after it.
     */
    #[RunInSeparateProcess]
    public function test_a_throwing_destructor_does_not_leave_the_rest_of_the_chain_behind(): void
    {
        $log = new ArrayObject();
        $seq = self::unrealizedChain(100_000, $log, [50_000]);

        try {
            unset($seq);
            $this->fail('The exception from the destructor was swallowed.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('boom 50000', $runtimeException->getMessage());
        }

        $this->assertSame(['released'], $log->getArrayCopy());

        // The drain is not left marked as running: a later release still
        // drains on its own instead of queueing forever.
        $later = new ArrayObject();
        $again = self::unrealizedChain(100_000, $later);
        unset($again);

        $this->assertSame(['released'], $later->getArrayCopy());
    }

    /**
     * A generator `finally` that suspends its fiber in the middle of a drain
     * does not stall releases elsewhere: those drain on their own stack.
     */
    #[RunInSeparateProcess]
    public function test_a_fiber_suspended_mid_release_does_not_stall_other_releases(): void
    {
        $fiberLog = new ArrayObject();
        $fiber = new Fiber(function () use ($fiberLog): void {
            $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->suspendOnRelease($fiberLog));
            $walked = $seq;
            for ($i = 0; $i < 10_000; ++$i) {
                $walked = $walked->cdr();
            }

            unset($walked, $seq);
        });

        $fiber->start();
        $this->assertTrue($fiber->isSuspended());

        $mainLog = new ArrayObject();
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(300_000, $mainLog));
        $this->walk($seq);
        unset($seq);

        $this->assertSame(['released'], $mainLog->getArrayCopy());

        $fiber->resume();

        $this->assertTrue($fiber->isTerminated());
        $this->assertSame(['suspended', 'resumed', 'released'], $fiberLog->getArrayCopy());
    }

    /**
     * Two fibers suspended mid-release can finish in either order. Neither
     * may leave the other as the owner of the queue, or a later release in
     * that fiber would queue its links with nobody draining them.
     */
    #[RunInSeparateProcess]
    public function test_drains_in_two_fibers_finishing_in_start_order_leave_no_stale_owner(): void
    {
        $later = new ArrayObject();
        $first = new Fiber(function () use ($later): void {
            $this->releaseSuspending(new ArrayObject());
            Fiber::suspend();

            $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(100_000, $later));
            $this->walk($seq);
            unset($seq);
        });
        $second = new Fiber(function (): void {
            $this->releaseSuspending(new ArrayObject());
        });

        $first->start();
        $second->start();
        $first->resume();
        $second->resume();
        $first->resume();

        $this->assertTrue($first->isTerminated());
        $this->assertSame(['released'], $later->getArrayCopy());
    }

    /**
     * A fiber dropped while suspended mid-release is destroyed and unwinds, and
     * releases elsewhere drain normally afterwards.
     */
    #[RunInSeparateProcess]
    public function test_a_fiber_dropped_mid_release_is_destroyed(): void
    {
        $fiberLog = new ArrayObject();
        $fiber = new Fiber(function () use ($fiberLog): void {
            $this->releaseSuspending($fiberLog);
        });
        $fiber->start();
        $this->assertSame(['suspended'], $fiberLog->getArrayCopy());

        $fiber = null;

        $this->assertSame(['suspended', 'released'], $fiberLog->getArrayCopy());

        $mainLog = new ArrayObject();
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(300_000, $mainLog));
        $this->walk($seq);
        unset($seq);

        $this->assertSame(['released'], $mainLog->getArrayCopy());
    }

    /**
     * Links still queued when a fiber is dropped mid-drain are freed by the
     * next seq built, not left until the next long release.
     */
    #[RunInSeparateProcess]
    public function test_links_a_dropped_fiber_left_queued_are_freed_by_the_next_seq_built(): void
    {
        $queuedLog = new ArrayObject();
        $this->leaveQueuedByADroppedFiber($this->ints(100_000, $queuedLog));
        $this->assertSame([], $queuedLog->getArrayCopy(), 'nothing left queued: the test does not exercise the leftover');

        LazySeq::empty($this->hasher, $this->equalizer);

        $this->assertSame(['released'], $queuedLog->getArrayCopy());
    }

    /**
     * An error from a drain that building a seq ran never costs that build
     * its seq: the next release throws it.
     */
    #[RunInSeparateProcess]
    public function test_an_error_from_a_drain_a_build_ran_is_thrown_by_the_next_release(): void
    {
        $queuedLog = new ArrayObject();
        $this->leaveQueuedByADroppedFiber($this->ints(100_000, $queuedLog, $this->bomb('deferred')));

        $built = LazySeq::empty($this->hasher, $this->equalizer);
        $this->assertInstanceOf(LazySeq::class, $built);

        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(300_000, new ArrayObject()));
        $this->walk($seq);
        try {
            unset($seq);
            $this->fail('The deferred error was lost.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('deferred', $runtimeException->getMessage());
        }
    }

    /**
     * After shutdown functions, PHP calls the destructor of every object still
     * alive. Code that runs later, such as an output buffer callback, must
     * still read every seq in full.
     */
    public function test_seqs_still_alive_read_in_full_after_the_shutdown_destructor_pass(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\ChunkedSeq;
        use Phel\Lang\Collections\LazySeq\LazySeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        final class Held { public static array $seqs = []; }
        $count = static function (iterable $seq): int { $n = 0; foreach ($seq as $_) { ++$n; } return $n; };
        $range = static function (int $n): Generator { for ($i = 0; $i < $n; ++$i) { yield $i; } };
        $walked = LazySeq::fromGenerator(new Hasher(), new Equalizer(), $range(100));
        $count($walked);
        $chunked = ChunkedSeq::fromGenerator(new Hasher(), new Equalizer(), $range(100));
        $count($chunked);
        Held::$seqs = [
            $walked,
            $chunked,
            ChunkedSeq::fromArray(new Hasher(), new Equalizer(), range(0, 99)),
        ];
        ob_start(static fn (string $buffer): string => $buffer . implode(' ', array_map($count, Held::$seqs)));
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('100 100 100', $process->stdout);
    }

    /**
     * A shutdown function that calls `exit()` stops the ones after it. The
     * destructor pass still must not empty a seq an output buffer callback
     * reads later.
     */
    public function test_an_exit_in_a_shutdown_function_leaves_live_seqs_whole(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\LazySeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        final class Held { public static ?LazySeq $seq = null; }
        $count = static function (iterable $seq): int { $n = 0; foreach ($seq as $_) { ++$n; } return $n; };
        Held::$seq = LazySeq::fromGenerator(new Hasher(), new Equalizer(), (static function (): Generator { for ($i = 0; $i < 1_000; ++$i) { yield $i; } })());
        $count(Held::$seq);
        register_shutdown_function(static function (): void { exit(); });
        ob_start(static fn (string $buffer): string => $buffer . $count(Held::$seq));
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('1000', $process->stdout);
    }

    /**
     * A cycle collection calls destructors on every cycle member before it
     * frees any, and a destructor can resurrect them. Neither may see a seq
     * that an earlier destructor in the same collection emptied.
     */
    #[RunInSeparateProcess]
    public function test_a_cycle_collection_leaves_seqs_whole_for_other_destructors(): void
    {
        $log = new ArrayObject();
        for ($i = 0; $i < 40; ++$i) {
            $reader = new class($log) {
                public mixed $seq = null;

                /**
                 * @param ArrayObject<int, int|string> $log
                 */
                public function __construct(private readonly ArrayObject $log) {}

                public function __destruct()
                {
                    $count = 0;
                    foreach ($this->seq as $_) {
                        ++$count;
                    }

                    $this->log[] = $count;
                }
            };
            $reader->seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(64, new ArrayObject(), $reader));
            $this->walk($reader->seq);
            unset($reader);
        }

        gc_collect_cycles();

        $this->assertSame(array_fill(0, 40, 64), $log->getArrayCopy());
    }

    #[RunInSeparateProcess]
    public function test_a_seq_resurrected_during_a_cycle_collection_stays_whole(): void
    {
        $saved = new ArrayObject();
        for ($i = 0; $i < 40; ++$i) {
            $saver = new class($saved) {
                public mixed $seq = null;

                public mixed $self = null;

                /**
                 * @param ArrayObject<int, mixed> $saved
                 */
                public function __construct(private readonly ArrayObject $saved) {}

                public function __destruct()
                {
                    $this->saved[] = $this->seq;
                }
            };
            $saver->self = $saver;
            $saver->seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(64, new ArrayObject(), $saver));
            $this->walk($saver->seq);
            unset($saver);
        }

        gc_collect_cycles();

        $this->assertCount(40, $saved);
        foreach ($saved as $seq) {
            $this->assertIsIterable($seq);
            $this->assertSame(64, $this->walk($seq));
        }
    }

    /**
     * Every destructor that throws during a release surfaces: the first error
     * is thrown, with each later one at the end of its previous chain.
     */
    #[RunInSeparateProcess]
    public function test_every_error_from_a_release_is_chained(): void
    {
        $log = new ArrayObject();
        $seq = self::unrealizedChain(100_000, $log, [10_000, 50_000, 90_000]);

        $messages = [];
        try {
            unset($seq);
        } catch (RuntimeException $runtimeException) {
            for ($error = $runtimeException; $error instanceof Throwable; $error = $error->getPrevious()) {
                $messages[] = $error->getMessage();
            }
        }

        $this->assertSame(['boom 10000', 'boom 50000', 'boom 90000'], $messages);
        $this->assertSame(['released'], $log->getArrayCopy());
    }

    /**
     * Errors that share a cause still chain without a loop: the shared cause
     * appears once, after the first error.
     */
    #[RunInSeparateProcess]
    public function test_errors_with_a_shared_cause_chain_without_a_loop(): void
    {
        // A looping chain would spin forever; fail instead.
        set_time_limit(60);
        $cause = new RuntimeException('cause');
        $seq = self::unrealizedChain(100_000, new ArrayObject(), [10_000, 50_000, 90_000], $cause);

        $messages = [];
        try {
            unset($seq);
        } catch (RuntimeException $runtimeException) {
            for ($error = $runtimeException; $error instanceof Throwable && count($messages) < 10; $error = $error->getPrevious()) {
                $messages[] = $error->getMessage();
            }
        }

        $this->assertSame(['boom 10000', 'cause', 'boom 50000', 'boom 90000'], $messages);
    }

    /**
     * Element and spine links are freed in turn when each element is itself a
     * lazy seq. With 1, 2, 3 or 7 destructor calls per element, and every
     * offset of the cut, the spine must still be cut.
     */
    #[RunInSeparateProcess]
    #[DoesNotPerformAssertions]
    public function test_a_seq_of_small_seqs_is_released_whatever_the_shape(): void
    {
        foreach ([1 => 2, 2 => 3, 3 => 4, 7 => 8] as $calls => $offsets) {
            for ($offset = 0; $offset < $offsets; ++$offset) {
                $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->smallSeqs(100_000, $calls));
                foreach ($seq as $element) {
                    $this->walk($element);
                }

                unset($element);
                for ($i = 0; $i < $offset; ++$i) {
                    $drop = LazySeq::empty($this->hasher, $this->equalizer);
                    unset($drop);
                }

                unset($seq);
            }
        }
    }

    /**
     * Shutdown functions registered after the first seq was built, output
     * buffer callbacks and destructors of objects held in statics all run
     * around PHP's shutdown destructor pass, and each may release a long seq.
     */
    #[DataProvider('shutdownReleases')]
    public function test_a_long_seq_released_during_shutdown_does_not_crash(string $setup): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\LazySeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        $release = static function (): void {
            $seq = LazySeq::fromGenerator(new Hasher(), new Equalizer(), (static function (): Generator {
                for ($i = 0; $i < 300_000; ++$i) {
                    yield $i;
                }
            })());
            $count = 0;
            foreach ($seq as $_) {
                ++$count;
            }
            unset($seq);
            fwrite(STDERR, "released {$count}\n");
        };
        LazySeq::empty(new Hasher(), new Equalizer());
        PHP . "\n" . $setup, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertStringContainsString('released 300000', $process->stderr);
    }

    /**
     * A seq streamed without holding its head during shutdown is still freed
     * as it goes: the links kept there wait only for the next seq built.
     */
    public function test_a_seq_streamed_during_shutdown_is_freed_as_it_goes(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=64M', '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\LazySeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        LazySeq::empty(new Hasher(), new Equalizer());
        register_shutdown_function(static function (): void {
            $seq = LazySeq::fromGenerator(new Hasher(), new Equalizer(), (static function (): Generator {
                for ($i = 0; $i < 1_000_000; ++$i) {
                    yield $i;
                }
            })());
            for ($n = 0; $n < 1_000_000; ++$n) {
                $seq = $seq->cdr();
            }
            echo $n;
        });
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('1000000', $process->stdout);
    }

    /**
     * A shutdown function registered by another one runs after the first
     * mark of the destructor pass, which then registers itself again.
     */
    public function test_a_seq_streamed_in_a_nested_shutdown_function_is_freed_as_it_goes(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=64M', '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\LazySeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        LazySeq::empty(new Hasher(), new Equalizer());
        register_shutdown_function(static function (): void {
            register_shutdown_function(static function (): void {
                $seq = LazySeq::fromGenerator(new Hasher(), new Equalizer(), (static function (): Generator {
                    for ($i = 0; $i < 1_000_000; ++$i) {
                        yield $i;
                    }
                })());
                for ($n = 0; $n < 1_000_000; ++$n) {
                    $seq = $seq->cdr();
                }
                echo $n;
            });
        });
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('1000000', $process->stdout);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shutdownReleases(): iterable
    {
        yield 'shutdown function' => ['register_shutdown_function($release);'];
        yield 'output buffer callback' => ['ob_start(static function (string $buffer) use ($release): string { $release(); return $buffer; });'];
        yield 'destructor of a static' => ['final class Holder { public static ?object $held = null; } Holder::$held = new class($release) { public function __construct(private $release) {} public function __destruct() { ($this->release)(); } };'];
    }

    /**
     * In PHP's destructor pass, a destructor that builds a seq must not free
     * the links kept so far: their own destructors already ran, so freeing
     * them would recurse through a long seq released afterwards.
     */
    #[DataProvider('walkedSeqClasses')]
    public function test_a_seq_built_in_the_destructor_pass_keeps_kept_links(string $class, int $size): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\LazySeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        $class = $argv[2];
        $size = (int) $argv[3];
        final class Holder { public ?object $seq = null; }
        final class Builder {
            public function __construct(private Holder $holder, private string $class) {}
            public function __destruct() {
                $built = $this->class::fromGenerator(new Hasher(), new Equalizer(), (static function (): Generator {
                    yield 1;
                    yield 2;
                })());
                $built->cdr();
                $this->holder->seq = null;
                fwrite(STDERR, "released\n");
            }
        }
        final class Held { public static array $objects = []; }
        $holder = new Holder();
        $holder->seq = $class::fromGenerator(new Hasher(), new Equalizer(), (static function () use ($size): Generator {
            for ($i = 0; $i < $size; ++$i) {
                yield $i;
            }
        })());
        foreach ($holder->seq as $_) {
        }
        // Fill the freed object slots, so the builder gets a higher handle than
        // every link and the destructor pass reaches it last.
        $pad = [];
        for ($i = 0; $i < 10_000; ++$i) {
            $pad[] = new stdClass();
        }
        Held::$objects = [$holder, $pad, new Builder($holder, $class)];
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php', $class, (string) $size]);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertStringContainsString('released', $process->stderr);
    }

    /**
     * @return iterable<string, array{class-string, int}>
     */
    public static function walkedSeqClasses(): iterable
    {
        yield 'lazy seq' => [LazySeq::class, 300_000];
        // One thunk per 32-element chunk.
        yield 'chunked seq' => [ChunkedSeq::class, 3_000_000];
    }

    /**
     * A long unread chain of `cons` cells held in a static is still alive at
     * shutdown, so only PHP's own cleanup frees it.
     */
    public function test_a_long_unread_cons_chain_held_at_shutdown_does_not_crash(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
        require $argv[1];
        use Phel\Lang\Collections\LazySeq\LazySeq;
        use Phel\Lang\Equalizer;
        use Phel\Lang\Hasher;
        use Phel\Lang\SeqInterface;
        final class Held { public static ?SeqInterface $seq = null; }
        $seq = LazySeq::empty(new Hasher(), new Equalizer());
        for ($i = 0; $i < 300_000; ++$i) {
            $seq = $seq->cons($i);
        }
        Held::$seq = $seq;
        unset($seq);
        echo Held::$seq->first();
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('299999', $process->stdout);
    }

    /**
     * Walks 10,000 elements of a seq whose generator suspends the current
     * fiber in its `finally`, then releases it, which suspends mid-drain.
     *
     * @param ArrayObject<int, string> $log
     */
    private function releaseSuspending(ArrayObject $log): void
    {
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->suspendOnRelease($log));
        $walked = $seq;
        for ($i = 0; $i < 10_000; ++$i) {
            $walked = $walked->cdr();
        }

        unset($walked, $seq);
    }

    /**
     * Releases `$values`, walked, inside a fiber that suspends mid-drain, then
     * drops the fiber, so the rest of `$values` stays queued.
     *
     * @param Generator<int, mixed> $values
     */
    private function leaveQueuedByADroppedFiber(Generator $values): void
    {
        $fiberLog = new ArrayObject();
        $fiber = new Fiber(function () use ($fiberLog, $values): void {
            $hasher = $this->hasher;
            $equalizer = $this->equalizer;
            // Freeing this cell frees the long seq first, which queues its
            // rest, then suspends the fiber in the generator's `finally`.
            $suspending = $this->suspendOnRelease($fiberLog);
            $suspending->current();

            $long = LazySeq::fromGenerator($hasher, $equalizer, $values);
            $this->walk($long);
            $cell = new Cons($hasher, $equalizer, $long, LazySeq::fromArray($hasher, $equalizer, [$suspending]));
            unset($long, $suspending);
            // The cell sits at the end of a 1,000-link chain, past the first
            // cut, so a drain is running when it is freed.
            $seq = new LazySeq($hasher, $equalizer, static fn(): Cons => $cell);
            for ($i = 0; $i < 1_000; ++$i) {
                $next = $seq;
                $seq = new LazySeq($hasher, $equalizer, static fn(): Cons => new Cons($hasher, $equalizer, $i, $next));
            }

            unset($cell, $next);
            unset($seq);
        });
        $fiber->start();
        $this->assertSame(['suspended'], $fiberLog->getArrayCopy());
    }

    /**
     * @param ArrayObject<int, string> $log
     *
     * @return Generator<int, int|object>
     */
    private function ints(int $n, ArrayObject $log, ?object $last = null): Generator
    {
        for ($i = 0; $i < $n - 1; ++$i) {
            yield $i;
        }

        // The last element is the marker, so it is freed with the end of the
        // chain, not when the generator finishes. A given `$last` takes its
        // place, to close a cycle through the seq.
        yield $last ?? $this->marker($log);
    }

    /**
     * The marker first, so it is freed with the head of the chain, then ints,
     * then an error in place of the last element, holding `$holder`.
     *
     * @param ArrayObject<string, mixed>|null $holder
     *
     * @return Generator<int, int|object>
     */
    private function intsThenThrow(int $n, object $marker, ?ArrayObject $holder = null): Generator
    {
        yield $marker;
        for ($i = 1; $i < $n - 1; ++$i) {
            yield $i;
        }

        throw new class($holder) extends RuntimeException {
            /**
             * @param ArrayObject<string, mixed>|null $held
             */
            public function __construct(public readonly ?ArrayObject $held)
            {
                parent::__construct('boom');
            }
        };
    }

    /**
     * @param ArrayObject<int, string> $log
     *
     * @return Generator<int, int>
     */
    private function suspendOnRelease(ArrayObject $log): Generator
    {
        $marker = $this->marker($log);
        try {
            for ($i = 0; ; ++$i) {
                yield $i;
            }
        } finally {
            $log[] = 'suspended';
            Fiber::suspend();
            $log[] = 'resumed';
            unset($marker);
        }
    }

    /**
     * @param iterable<int, int> $source
     *
     * @return Generator<int, int>
     */
    private function mapInc(iterable $source): Generator
    {
        foreach ($source as $value) {
            yield $value + 1;
        }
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

    /**
     * Elements that are realized lazy seqs whose release makes `$calls`
     * destructor calls each.
     *
     * @return Generator<int, LazySeq<mixed>>
     */
    private function smallSeqs(int $n, int $calls): Generator
    {
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        for ($i = 0; $i < $n; ++$i) {
            $element = LazySeq::empty($hasher, $equalizer);
            for ($j = 1; $j < $calls; ++$j) {
                $rest = $element;
                $element = new LazySeq($hasher, $equalizer, static fn(): Cons => new Cons($hasher, $equalizer, $j, $rest));
            }

            yield $element;
        }
    }

    /**
     * @param iterable<mixed, mixed> $seq
     */
    private function walk(iterable $seq): int
    {
        $count = 0;
        foreach ($seq as $_) {
            ++$count;
        }

        return $count;
    }

    /**
     * An unrealized chain built from its end, each link a thunk over the next.
     * The last link holds a marker that logs when it is freed, and each link
     * in `$bombsAt` holds an object whose destructor throws `boom <index>`,
     * with `$cause` as its previous error.
     *
     * @param ArrayObject<int, string> $log
     * @param list<int>                $bombsAt
     *
     * @return LazySeq<int>
     */
    private function unrealizedChain(int $n, ArrayObject $log, array $bombsAt = [], ?Throwable $cause = null): LazySeq
    {
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $extra = $this->marker($log);
        $seq = LazySeq::empty($hasher, $equalizer);
        for ($i = $n - 1; $i >= 0; --$i) {
            $next = $seq;
            $seq = new LazySeq(
                $hasher,
                $equalizer,
                static fn(): Cons => new Cons($hasher, $equalizer, [$i, $extra], $next),
            );
            $extra = in_array($i, $bombsAt, true) ? $this->bomb('boom ' . $i, $cause) : null;
        }

        return $seq;
    }

    /**
     * @param ArrayObject<int, string> $log
     */
    private function marker(ArrayObject $log): object
    {
        return new readonly class($log) {
            /**
             * @param ArrayObject<int, string> $log
             */
            public function __construct(private ArrayObject $log) {}

            public function __destruct()
            {
                $this->log[] = 'released';
            }
        };
    }

    private function bomb(string $message = 'boom', ?Throwable $cause = null): object
    {
        return new readonly class($message, $cause) {
            public function __construct(private string $message, private ?Throwable $cause) {}

            public function __destruct()
            {
                throw new RuntimeException($this->message, 0, $this->cause);
            }
        };
    }
}

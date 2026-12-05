<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use ArrayObject;
use Fiber;
use Generator;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\LazySeq;
use PhelTest\Support\Subprocess;
use PhelTest\Unit\Lang\Collections\ModuloHasher;
use PhelTest\Unit\Lang\Collections\SimpleEqualizer;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function dirname;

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
    public function test_a_walked_chunked_seq_is_released(): void
    {
        $log = new ArrayObject();
        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(3_000_000, $log));

        $this->assertSame(3_000_000, $this->walk($seq));

        unset($seq);

        $this->assertSame(['released'], $log->getArrayCopy());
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
     * Known limit (#4033): an unread generator seq keeps its generator, which
     * holds the seq it reads from, and that chain is still freed recursively.
     * Measured on macOS with an 8 MB stack: it crashes between 20,000 and
     * 40,000 levels, and between 5,000 and 10,000 inside a fiber.
     */
    #[RunInSeparateProcess]
    public function test_nested_unread_take_wrappers_are_released(): void
    {
        $this->markTestSkipped('Releasing deeply nested unread take wrappers still recurses (#4033).');

        $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->ints(10, new ArrayObject()));
        for ($i = 0; $i < 100_000; ++$i) {
            $seq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $this->take(5, $seq));
        }

        $this->assertFalse($seq->isRealized());

        unset($seq);

        $this->addToAssertionCount(1);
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
        $seq = self::unrealizedChain(100_000, $log, 50_000);

        try {
            unset($seq);
            $this->fail('The exception from the destructor was swallowed.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('boom', $runtimeException->getMessage());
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
        // Enough destructor calls before shutdown that the pass reaches cuts.
        for ($i = 0; $i < 100; ++$i) {
            LazySeq::fromGenerator(new Hasher(), new Equalizer(), $range(1));
        }
        ob_start(static fn (string $buffer): string => $buffer . implode(' ', array_map($count, Held::$seqs)));
        PHP, dirname(__DIR__, 6) . '/vendor/autoload.php']);

        $this->assertSame(0, $process->exitCode, $process->stderr);
        $this->assertSame('100 100 100', $process->stdout);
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
     * @param iterable<int, int> $source
     *
     * @return Generator<int, int>
     */
    private function take(int $n, iterable $source): Generator
    {
        if ($n <= 0) {
            return;
        }

        foreach ($source as $value) {
            yield $value;
            if (--$n === 0) {
                return;
            }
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
     * The last link holds a marker that logs when it is freed, and the link at
     * `$bombAt` holds an object whose destructor throws.
     *
     * @param ArrayObject<int, string> $log
     *
     * @return LazySeq<int>
     */
    private function unrealizedChain(int $n, ArrayObject $log, ?int $bombAt = null): LazySeq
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
            $extra = $i === $bombAt ? $this->bomb() : null;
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

    private function bomb(): object
    {
        return new class() {
            public function __destruct()
            {
                throw new RuntimeException('boom');
            }
        };
    }
}

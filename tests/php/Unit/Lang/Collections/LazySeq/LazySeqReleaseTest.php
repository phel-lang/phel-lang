<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use ArrayObject;
use Fiber;
use Generator;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\LazySeq;
use PhelTest\Unit\Lang\Collections\ModuloHasher;
use PhelTest\Unit\Lang\Collections\SimpleEqualizer;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Releasing a long lazy seq must not recurse once per link: PHP frees nested
 * objects recursively with no stack guard, so a chain past about 60,000 links
 * (20,000 in a fiber) segfaulted. Every test runs in its own process, so a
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
     * It crashes past about 20,000 levels, 5,000 to 10,000 inside a fiber.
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
    private function ints(int $n, ArrayObject $log): Generator
    {
        for ($i = 0; $i < $n - 1; ++$i) {
            yield $i;
        }

        // The last element is the marker, so it is freed with the end of the
        // chain, not when the generator finishes.
        yield $this->marker($log);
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

<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use DomainException;
use Fiber;
use Generator;
use LogicException;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\TypeFactory;
use PhelTest\Unit\Lang\Collections\ModuloHasher;
use PhelTest\Unit\Lang\Collections\SimpleEqualizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class LazySeqErrorTest extends TestCase
{
    private ModuloHasher $hasher;

    private SimpleEqualizer $equalizer;

    protected function setUp(): void
    {
        $this->hasher = new ModuloHasher();
        $this->equalizer = new SimpleEqualizer();
    }

    public function test_a_thunk_that_threw_runs_again_on_the_next_read(): void
    {
        $calls = 0;
        $seq = new LazySeq($this->hasher, $this->equalizer, static function () use (&$calls): never {
            ++$calls;

            throw new RuntimeException('boom');
        });

        $this->assertSame('boom', $this->errorOf(static fn(): array => $seq->toArray())?->getMessage());
        $this->assertSame('boom', $this->errorOf(static fn(): array => $seq->toArray())?->getMessage());
        $this->assertSame('boom', $this->errorOf(static fn(): mixed => $seq->first())?->getMessage());
        $this->assertSame(3, $calls);
        $this->assertFalse($seq->isRealized());
    }

    public function test_a_thunk_that_threw_once_keeps_its_value_after_the_retry(): void
    {
        $calls = 0;
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $seq = new LazySeq($hasher, $equalizer, static function () use (&$calls, $hasher, $equalizer): Cons {
            if (++$calls === 1) {
                throw new RuntimeException('boom');
            }

            return new Cons($hasher, $equalizer, 1, LazySeq::empty($hasher, $equalizer));
        });

        $this->assertInstanceOf(RuntimeException::class, $this->errorOf(static fn(): array => $seq->toArray()));
        $this->assertSame([1], $seq->toArray());
        $this->assertSame([1], $seq->toArray());
        $this->assertSame(2, $calls);
        $this->assertTrue($seq->isRealized());
    }

    public function test_a_nested_thunk_that_threw_runs_again_and_not_the_one_around_it(): void
    {
        $outer = 0;
        $inner = 0;
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $seq = new LazySeq($hasher, $equalizer, static function () use (&$outer, &$inner, $hasher, $equalizer): LazySeq {
            ++$outer;

            return new LazySeq($hasher, $equalizer, static function () use (&$inner, $hasher, $equalizer): Cons {
                if (++$inner === 1) {
                    throw new RuntimeException('boom');
                }

                return new Cons($hasher, $equalizer, 1, LazySeq::empty($hasher, $equalizer));
            });
        });

        $this->assertInstanceOf(RuntimeException::class, $this->errorOf(static fn(): array => $seq->toArray()));
        $this->assertSame([1], $seq->toArray());
        $this->assertSame(1, $outer);
        $this->assertSame(2, $inner);
    }

    public function test_a_failed_tail_throws_on_every_read_instead_of_ending_the_seq(): void
    {
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $seq = new LazySeq($hasher, $equalizer, static fn(): Cons => new Cons(
            $hasher,
            $equalizer,
            1,
            new LazySeq($hasher, $equalizer, static fn(): never => throw new RuntimeException('boom')),
        ));

        for ($i = 0; $i < 3; ++$i) {
            $this->assertSame('boom', $this->errorOf(static fn(): array => $seq->toArray())?->getMessage());
            $this->assertSame('boom', $this->errorOf(static fn(): int => $seq->count())?->getMessage());
            $this->assertSame('boom', $this->errorOf(static fn(): array => iterator_to_array($seq, false))?->getMessage());
        }
    }

    public function test_a_generator_seq_that_threw_names_the_error_on_later_reads_without_calling_the_function_again(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(2, $calls));

        $first = $this->errorOf(static fn(): array => $seq->toArray());
        $this->assertInstanceOf(DomainException::class, $first);
        $this->assertSame('boom at 2', $first->getMessage());
        $this->assertSame(3, $calls);

        foreach ([
            static fn(): array => $seq->toArray(),
            static fn(): int => $seq->count(),
            static fn(): array => iterator_to_array($seq, false),
            static fn(): array => $seq->toArray(),
        ] as $read) {
            $this->assertEarlierFailure('DomainException: boom at 2', $this->errorOf($read));
        }

        $this->assertSame(3, $calls);
    }

    public function test_a_generator_seq_that_threw_on_its_first_element_names_the_error_on_later_reads(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(0, $calls));

        $this->assertInstanceOf(DomainException::class, $this->errorOf(static fn(): mixed => $seq->first()));
        $this->assertEarlierFailure('DomainException: boom at 0', $this->errorOf(static fn(): mixed => $seq->first()));
        $this->assertSame(1, $calls);
    }

    public function test_a_meta_copy_of_a_failed_generator_seq_shares_its_failure(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(0, $calls));
        $copy = $seq->withMeta($this->meta());

        $this->assertInstanceOf(DomainException::class, $this->errorOf(static fn(): array => $copy->toArray()));
        $this->assertEarlierFailure('DomainException: boom at 0', $this->errorOf(static fn(): array => $copy->toArray()));
        $this->assertEarlierFailure('DomainException: boom at 0', $this->errorOf(static fn(): array => $seq->toArray()));
        $this->assertSame(1, $calls);
    }

    public function test_the_first_throw_keeps_the_error_untouched(): void
    {
        if (ini_get('zend.exception_ignore_args') === '1') {
            $this->markTestSkipped('traces carry no arguments with zend.exception_ignore_args on');
        }

        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(1, $calls));

        $error = $this->errorOf(fn(): array => $this->walkGiven($seq));

        $this->assertInstanceOf(DomainException::class, $error);
        $this->assertNotSame([], array_filter($error->getTrace(), static fn(array $frame): bool => ($frame['args'] ?? []) !== []));
        $this->assertNull($error->getPrevious());
        $this->assertInstanceOf(RuntimeException::class, $this->errorOf(static fn(): array => $seq->toArray()));
        $this->assertNull($error->getPrevious());
    }

    public function test_reads_from_a_finally_with_another_error_in_flight_change_no_error(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(0, $calls));
        $first = $this->errorOf(static fn(): mixed => $seq->first());

        $later = [];
        for ($i = 0; $i < 3; ++$i) {
            $later[] = $this->errorOf(static function () use ($seq, $i): void {
                try {
                    throw new LogicException('other ' . $i);
                } finally {
                    $seq->first();
                }
            });
        }

        $this->assertInstanceOf(DomainException::class, $first);
        $this->assertNull($first->getPrevious());
        foreach ($later as $i => $error) {
            $this->assertInstanceOf(RuntimeException::class, $error);
            $previous = $error->getPrevious();
            $this->assertInstanceOf(LogicException::class, $previous);
            $this->assertSame('other ' . $i, $previous->getMessage());
            $this->assertNull($previous->getPrevious());
        }
    }

    public function test_a_generator_seq_whose_fiber_was_dropped_mid_read_fails_instead_of_ending(): void
    {
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->suspendingAt(2));

        $fiber = new Fiber(static fn(): array => $seq->toArray());
        $fiber->start();
        unset($fiber);

        $message = 'A generator-backed seq was read after an earlier read of it was interrupted, so its generator cannot run again.';
        for ($i = 0; $i < 2; ++$i) {
            $error = $this->errorOf(static fn(): array => $seq->toArray());
            $this->assertInstanceOf(RuntimeException::class, $error);
            $this->assertSame($message, $error->getMessage());
        }
    }

    public function test_a_retry_through_a_meta_copy_realizes_the_original_too(): void
    {
        $calls = 0;
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $seq = new LazySeq($hasher, $equalizer, static function () use (&$calls, $hasher, $equalizer): Cons {
            if (++$calls === 1) {
                throw new RuntimeException('boom');
            }

            return new Cons($hasher, $equalizer, 1, LazySeq::empty($hasher, $equalizer));
        });
        $copy = $seq->withMeta($this->meta());

        $this->assertInstanceOf(RuntimeException::class, $this->errorOf(static fn(): array => $copy->toArray()));
        $this->assertSame([1], $copy->toArray());
        $this->assertSame([1], $seq->toArray());
        $this->assertSame(2, $calls);
    }

    public function test_a_read_of_a_seq_from_inside_its_own_body_throws(): void
    {
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $self = null;
        $seq = new LazySeq($hasher, $equalizer, static function () use (&$self, $hasher, $equalizer): Cons {
            /** @var LazySeq<int> $self */
            return new Cons($hasher, $equalizer, 1, $self->cdr());
        });
        $self = $seq;

        for ($i = 0; $i < 2; ++$i) {
            $error = $this->errorOf(static fn(): array => $seq->toArray());
            $this->assertInstanceOf(LogicException::class, $error);
            $this->assertSame('A lazy seq was read while its own body was being realized.', $error->getMessage());
        }
    }

    public function test_a_read_of_an_outer_seq_from_a_nested_body_throws(): void
    {
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $self = null;
        $seq = new LazySeq($hasher, $equalizer, static function () use (&$self, $hasher, $equalizer): LazySeq {
            return new LazySeq($hasher, $equalizer, static function () use (&$self): mixed {
                /** @var LazySeq<int> $self */
                return $self->first();
            });
        });
        $self = $seq;

        $this->assertInstanceOf(LogicException::class, $this->errorOf(static fn(): array => $seq->toArray()));
    }

    public function test_a_thunk_that_returned_its_own_seq_runs_again(): void
    {
        $calls = 0;
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $self = null;
        $seq = new LazySeq($hasher, $equalizer, static function () use (&$calls, &$self, $hasher, $equalizer): mixed {
            if (++$calls === 1) {
                return $self;
            }

            return new Cons($hasher, $equalizer, 1, LazySeq::empty($hasher, $equalizer));
        });
        $self = $seq;

        $this->assertInstanceOf(LogicException::class, $this->errorOf(static fn(): array => $seq->toArray()));
        $this->assertSame([1], $seq->toArray());
        $this->assertSame(2, $calls);
    }

    public function test_a_thunk_whose_fiber_was_dropped_runs_again(): void
    {
        $calls = 0;
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $seq = new LazySeq($hasher, $equalizer, static function () use (&$calls, $hasher, $equalizer): Cons {
            if (++$calls === 1) {
                Fiber::suspend();
            }

            return new Cons($hasher, $equalizer, 1, LazySeq::empty($hasher, $equalizer));
        });

        $fiber = new Fiber(static fn(): array => $seq->toArray());
        $fiber->start();
        $this->assertInstanceOf(LogicException::class, $this->errorOf(static fn(): array => $seq->toArray()));
        unset($fiber);

        $this->assertSame([1], $seq->toArray());
        $this->assertSame(2, $calls);
    }

    /**
     * @return Generator<int, int>
     */
    private function failingAt(int $index, int &$calls): Generator
    {
        for ($i = 0; $i < 5; ++$i) {
            ++$calls;
            if ($i === $index) {
                throw new DomainException('boom at ' . $i);
            }

            yield $i;
        }
    }

    /**
     * @return Generator<int, int>
     */
    private function suspendingAt(int $index): Generator
    {
        for ($i = 0; $i < 5; ++$i) {
            if ($i === $index) {
                Fiber::suspend();
            }

            yield $i;
        }
    }

    /**
     * @param LazySeq<int> $seq
     *
     * @return list<int>
     */
    private function walkGiven(LazySeq $seq): array
    {
        return $seq->toArray();
    }

    private function assertEarlierFailure(string $original, ?Throwable $error): void
    {
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertNotInstanceOf(DomainException::class, $error);
        $this->assertSame('A generator-backed seq failed on an earlier read with ' . $original, $error->getMessage());
        $this->assertNull($error->getPrevious());
    }

    /**
     * @param callable(): mixed $read
     */
    private function errorOf(callable $read): ?Throwable
    {
        try {
            $read();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function meta(): PersistentMapInterface
    {
        return TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
    }
}

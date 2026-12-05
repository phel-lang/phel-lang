<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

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

    public function test_a_generator_seq_that_threw_throws_the_same_error_without_calling_the_function_again(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(2, $calls));

        $first = $this->errorOf(static fn(): array => $seq->toArray());
        $this->assertInstanceOf(RuntimeException::class, $first);
        $this->assertSame(3, $calls);

        $this->assertSame($first, $this->errorOf(static fn(): array => $seq->toArray()));
        $this->assertSame($first, $this->errorOf(static fn(): int => $seq->count()));
        $this->assertSame($first, $this->errorOf(static fn(): array => iterator_to_array($seq, false)));
        $this->assertSame(3, $calls);
    }

    public function test_a_generator_seq_that_threw_on_its_first_element_throws_the_same_error(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(0, $calls));

        $first = $this->errorOf(static fn(): mixed => $seq->first());
        $this->assertInstanceOf(RuntimeException::class, $first);
        $this->assertSame($first, $this->errorOf(static fn(): mixed => $seq->first()));
        $this->assertSame(1, $calls);
    }

    public function test_a_meta_copy_of_a_failed_generator_seq_throws_the_same_error(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(0, $calls));
        $copy = $seq->withMeta($this->meta());

        $first = $this->errorOf(static fn(): array => $copy->toArray());
        $this->assertInstanceOf(RuntimeException::class, $first);
        $this->assertSame($first, $this->errorOf(static fn(): array => $copy->toArray()));
        $this->assertSame($first, $this->errorOf(static fn(): array => $seq->toArray()));
        $this->assertSame(1, $calls);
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

    public function test_a_kept_generator_error_drops_its_trace_arguments(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $this->failingAt(1, $calls));

        $error = $this->errorOf(static fn(): array => $seq->toArray());

        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame([], array_filter($error->getTrace(), static fn(array $frame): bool => isset($frame['args'])));
    }

    /**
     * @return Generator<int, int>
     */
    private function failingAt(int $index, int &$calls): Generator
    {
        for ($i = 0; $i < 5; ++$i) {
            ++$calls;
            if ($i === $index) {
                throw new RuntimeException('boom at ' . $i);
            }

            yield $i;
        }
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

<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Printer;

use Generator;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\GeneratorReleaseAnchor;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\TypeFactory;
use Phel\Shared\Printer\Printer;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class RealizedOnlyPrinterTest extends TestCase
{
    private Printer $printer;

    protected function setUp(): void
    {
        $this->printer = new Printer(readable: true, realizedOnly: true);
    }

    public function test_an_unrealized_lazy_seq_prints_without_running_its_body(): void
    {
        $calls = 0;
        $seq = $this->lazy(static function () use (&$calls): null {
            ++$calls;

            return null;
        });

        $this->assertSame('(...)', $this->printer->print($seq));
        $this->assertSame(0, $calls);
    }

    public function test_a_failed_lazy_seq_prints_its_realized_prefix_without_running_its_body_again(): void
    {
        $calls = 0;
        $tail = $this->lazy(static function () use (&$calls): never {
            ++$calls;

            throw new RuntimeException('boom');
        });
        $seq = $this->lazy(fn(): Cons => $this->cons(1, $this->lazy(fn(): Cons => $this->cons(2, $tail))));

        try {
            $seq->toArray();
        } catch (RuntimeException) {
        }

        $this->assertSame('(1 2 ...)', $this->printer->print($seq));
        $this->assertSame(1, $calls);
    }

    public function test_a_failed_generator_seq_prints_its_realized_prefix_without_advancing_it(): void
    {
        $calls = 0;
        $seq = LazySeq::fromGenerator($this->types()->getHasher(), $this->types()->getEqualizer(), $this->failingAt(2, $calls));

        try {
            $seq->toArray();
        } catch (Throwable) {
        }

        $this->assertSame('(0 1 ...)', $this->printer->print($seq));
        $this->assertSame(3, $calls);
    }

    public function test_a_chunked_seq_prints_only_its_pulled_chunks(): void
    {
        $calls = 0;
        $seq = ChunkedSeq::fromGenerator($this->types()->getHasher(), $this->types()->getEqualizer(), $this->failingAt(100, $calls), 4);

        $this->assertSame('(...)', $this->printer->print($seq));
        $this->assertSame(0, $calls);

        $seq->first();
        $pulled = $calls;

        $this->assertSame('(0 1 2 3 ...)', $this->printer->print($seq));
        $this->assertSame($pulled, $calls);
    }

    public function test_an_unread_anchored_chunked_seq_prints_without_running_its_generator(): void
    {
        $calls = 0;
        new ReflectionProperty(ChunkedSeq::class, 'untilAnchor')->setValue(null, 1);
        $seq = ChunkedSeq::fromGenerator($this->types()->getHasher(), $this->types()->getEqualizer(), $this->failingAt(100, $calls));
        $this->assertInstanceOf(GeneratorReleaseAnchor::class, new ReflectionProperty(ChunkedSeq::class, 'pending')->getValue($seq));

        $this->assertSame('(...)', $this->printer->print($seq));
        $this->assertSame(0, $calls);
        $this->assertInstanceOf(GeneratorReleaseAnchor::class, new ReflectionProperty(ChunkedSeq::class, 'pending')->getValue($seq));
    }

    public function test_a_fully_realized_seq_prints_whole(): void
    {
        $seq = LazySeq::fromArray($this->types()->getHasher(), $this->types()->getEqualizer(), [1, 2, 3]);
        $this->assertInstanceOf(LazySeq::class, $seq);
        $seq->toArray();

        $this->assertSame('(1 2 3)', $this->printer->print($seq));
    }

    public function test_an_infinite_seq_prints_only_what_was_read(): void
    {
        $seq = LazySeq::fromGenerator($this->types()->getHasher(), $this->types()->getEqualizer(), $this->naturals());
        $seq->cdr()?->first();

        $this->assertSame('(0 1 ...)', $this->printer->print($seq));
    }

    public function test_a_lazy_seq_nested_in_a_vector_prints_without_running_its_body(): void
    {
        $calls = 0;
        $seq = $this->lazy(static function () use (&$calls): null {
            ++$calls;

            return null;
        });

        $this->assertSame('[1 (...)]', $this->printer->print($this->types()->persistentVectorFromArray([1, $seq])));
        $this->assertSame(0, $calls);
    }

    /**
     * @param callable(): mixed $fn
     *
     * @return LazySeq<mixed>
     */
    private function lazy(callable $fn): LazySeq
    {
        return new LazySeq($this->types()->getHasher(), $this->types()->getEqualizer(), $fn);
    }

    /**
     * @param LazySeq<mixed> $rest
     *
     * @return Cons<mixed>
     */
    private function cons(mixed $first, LazySeq $rest): Cons
    {
        return new Cons($this->types()->getHasher(), $this->types()->getEqualizer(), $first, $rest);
    }

    /**
     * @return Generator<int, int>
     */
    private function failingAt(int $index, int &$calls): Generator
    {
        for ($i = 0; $i < 1000; ++$i) {
            ++$calls;
            if ($i === $index) {
                throw new RuntimeException('boom');
            }

            yield $i;
        }
    }

    /**
     * @return Generator<int, int>
     */
    private function naturals(): Generator
    {
        for ($i = 0; ; ++$i) {
            yield $i;
        }
    }

    private function types(): TypeFactory
    {
        return TypeFactory::getInstance();
    }
}

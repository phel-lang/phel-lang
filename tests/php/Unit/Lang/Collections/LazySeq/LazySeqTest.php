<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use ArrayIterator;
use Generator;
use Iterator;
use IteratorAggregate;
use Phel\Lang\Collections\Exceptions\NotASeqException;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\LazySeq\LazySeqInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\TypeFactory;
use PhelTest\Unit\Lang\Collections\ModuloHasher;
use PhelTest\Unit\Lang\Collections\SimpleEqualizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use WeakReference;

use function count;
use function gc_collect_cycles;
use function iterator_to_array;
use function sprintf;

final class LazySeqTest extends TestCase
{
    private ModuloHasher $hasher;

    private SimpleEqualizer $equalizer;

    protected function setUp(): void
    {
        $this->hasher = new ModuloHasher();
        $this->equalizer = new SimpleEqualizer();
    }

    /**
     * A `LazySeq` whose realized value is a `ChunkedSeq` used to yield only its
     * first element from `getIterator()`, because the walk assigned null to
     * anything that was not a `LazySeq` and stopped. `toArray()` merged the
     * same tail correctly, so the two traversals of one value disagreed
     * (#3020).
     */
    public function test_iterates_a_chunked_tail_to_the_end(): void
    {
        $lazySeq = new LazySeq(
            $this->hasher,
            $this->equalizer,
            fn(): ChunkedSeq => ChunkedSeq::fromGenerator(
                $this->hasher,
                $this->equalizer,
                (static function (): Generator {
                    yield from [1, 2, 3, 4];
                })(),
            ),
        );

        self::assertSame([1, 2, 3, 4], iterator_to_array($lazySeq, false));
    }

    /**
     * The two traversals must agree, which is the property that actually broke:
     * there was no error, just a shorter sequence from one of them.
     */
    public function test_iterator_and_to_array_agree_on_a_chunked_tail(): void
    {
        $make = fn(): LazySeq => new LazySeq(
            $this->hasher,
            $this->equalizer,
            fn(): ChunkedSeq => ChunkedSeq::fromGenerator(
                $this->hasher,
                $this->equalizer,
                (static function (): Generator {
                    yield from [1, 2, 3, 4];
                })(),
            ),
        );

        self::assertSame($make()->toArray(), iterator_to_array($make(), false));
    }

    public function test_creates_lazy_seq_from_function(): void
    {
        $callCount = 0;
        $lazySeq = new LazySeq(
            $this->hasher,
            $this->equalizer,
            static function () use (&$callCount): null {
                ++$callCount;
                return null;
            },
        );

        $this->assertFalse($lazySeq->isRealized());
        $this->assertSame(0, $callCount, 'Function should not be called until realization');

        $lazySeq->first();
        $this->assertTrue($lazySeq->isRealized());
        $this->assertSame(1, $callCount, 'Function should be called once');
    }

    public function test_caches_realized_values(): void
    {
        $callCount = 0;
        $lazySeq = new LazySeq(
            $this->hasher,
            $this->equalizer,
            function () use (&$callCount): ?LazySeq {
                ++$callCount;
                return LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);
            },
        );

        $first1 = $lazySeq->first();
        $first2 = $lazySeq->first();

        $this->assertSame($first1, $first2);
        $this->assertSame(1, $callCount, 'Function should only be called once');
    }

    public function test_creates_from_array(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3, 4, 5]);

        $this->assertSame(1, $lazySeq->first());
        $this->assertSame([1, 2, 3, 4, 5], $lazySeq->toArray());
    }

    public function test_from_array_reads_a_non_list_array_by_position(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, ['x' => 1, 7 => 2, 'y' => 3, 0 => 4]);

        self::assertSame([1, 2, 3, 4], $lazySeq->toArray());
        self::assertSame(2, $lazySeq->cdr()?->first());
    }

    public function test_from_array_ends_with_an_empty_seq_before_null(): void
    {
        $last = LazySeq::fromArray($this->hasher, $this->equalizer, [1])?->cdr();

        self::assertInstanceOf(LazySeq::class, $last);
        self::assertNull($last->first());
        self::assertNull($last->cdr());
    }

    public function test_from_array_realizes_no_node_before_it_is_read(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('k', 'v');
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], $meta);

        self::assertFalse($lazySeq->isRealized());
        self::assertSame(1, $lazySeq->first());

        $rest = $lazySeq->cdr();
        self::assertInstanceOf(LazySeq::class, $rest);
        self::assertFalse($rest->isRealized());
        self::assertSame($meta, $lazySeq->getMeta());
        self::assertNull($rest->getMeta());
    }

    public function test_from_array_releases_the_elements_a_held_tail_has_passed(): void
    {
        $objects = [];
        $refs = [];
        for ($i = 0; $i < 1024; ++$i) {
            $object = new stdClass();
            $objects[] = $object;
            $refs[] = WeakReference::create($object);
        }

        unset($object);
        $seq = LazySeq::fromArray($this->hasher, $this->equalizer, $objects);
        unset($objects);
        for ($step = 0; $step < 960; ++$step) {
            $seq = $seq?->cdr();
        }

        gc_collect_cycles();
        $released = count(array_filter($refs, static fn(WeakReference $ref): bool => !$ref->get() instanceof stdClass));

        self::assertSame(960, $released);
        self::assertSame($refs[960]->get(), $seq?->first());
    }

    #[DataProvider('provideStepsPastTheFirstElement')]
    public function test_from_array_held_tail_releases_the_first_element(int $steps): void
    {
        $array = range(1, 100);
        $array[0] = new stdClass();
        $first = WeakReference::create($array[0]);
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, $array);
        unset($array);
        for ($step = 0; $step < $steps; ++$step) {
            $lazySeq = $lazySeq?->cdr();
        }

        self::assertNotInstanceOf(stdClass::class, $first->get());
        self::assertSame($steps + 1, $lazySeq?->first());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideStepsPastTheFirstElement(): iterable
    {
        yield 'inside the first block' => [5];
        yield 'past the first block' => [40];
    }

    public function test_from_array_clone_walks_on_its_own_after_the_original(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);
        self::assertInstanceOf(LazySeq::class, $lazySeq);
        $clone = clone $lazySeq;

        self::assertSame([1, 2, 3], $lazySeq->toArray());
        self::assertSame([1, 2, 3], $clone->toArray());
    }

    public function test_from_array_clone_walks_on_its_own_before_the_original(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);
        self::assertInstanceOf(LazySeq::class, $lazySeq);
        $clone = clone $lazySeq;

        self::assertSame([1, 2, 3], $clone->toArray());
        self::assertSame([1, 2, 3], $lazySeq->toArray());
    }

    public function test_from_array_reads_a_later_element_through_its_reference_until_its_node_is_built(): void
    {
        $array = range(1, 100);
        $value = &$array[70];
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, $array);
        $value = 9;

        self::assertSame(9, $lazySeq?->toArray()[70]);
    }

    public function test_from_array_captures_an_element_when_its_node_is_built(): void
    {
        $array = [1, 2, 3];
        $head = &$array[0];
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, $array);
        $head = 99;

        self::assertSame([1, 2, 3], $lazySeq?->toArray());
    }

    /**
     * A step that copies the rest of a 100,000-element array allocates about 2 MB. A shared buffer that grows can add 64 KB to one step.
     *
     * @param array<int, int> $array
     */
    #[DataProvider('provideLongArrays')]
    public function test_from_array_step_copies_no_array(array $array): void
    {
        $seq = LazySeq::fromArray($this->hasher, $this->equalizer, $array);

        self::assertLessThan(262_144, $this->largestPeakRisePerStep($seq));
    }

    /**
     * @return iterable<string, array{array<int, int>}>
     */
    public static function provideLongArrays(): iterable
    {
        yield 'list' => [range(1, 100_000)];

        $withHole = range(1, 100_000);
        unset($withHole[0]);
        yield 'hole' => [$withHole];

        $deletedLeadingKey = [-1 => 0] + range(1, 100_000);
        unset($deletedLeadingKey[-1]);
        yield 'deleted leading key' => [$deletedLeadingKey];
    }

    public function test_creates_from_empty_array(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, []);

        $this->assertNotInstanceOf(LazySeq::class, $lazySeq);
    }

    public function test_creates_from_generator(): void
    {
        $generator = (static function (): Generator {
            yield 1;
            yield 2;
            yield 3;
        })();

        $lazySeq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        $this->assertSame(1, $lazySeq->first());
        $this->assertSame([1, 2, 3], $lazySeq->toArray());
    }

    public function test_creates_from_traversable_iterator(): void
    {
        $lazySeq = LazySeq::fromTraversable($this->hasher, $this->equalizer, new ArrayIterator([1, 2, 3]));

        $this->assertSame([1, 2, 3], $lazySeq->toArray());
    }

    public function test_creates_from_traversable_iterator_aggregate(): void
    {
        $aggregate = new class() implements IteratorAggregate {
            public function getIterator(): Iterator
            {
                return new ArrayIterator(['a', 'b']);
            }
        };

        $lazySeq = LazySeq::fromTraversable($this->hasher, $this->equalizer, $aggregate);

        $this->assertSame(['a', 'b'], $lazySeq->toArray());
    }

    public function test_from_traversable_delegates_a_generator(): void
    {
        $generator = (static function (): Generator {
            yield 1;
            yield 2;
        })();

        $lazySeq = LazySeq::fromTraversable($this->hasher, $this->equalizer, $generator);

        $this->assertSame([1, 2], $lazySeq->toArray());
    }

    public function test_from_traversable_pulls_lazily_from_an_infinite_iterator(): void
    {
        $pulled = 0;
        $infinite = (static function () use (&$pulled): Generator {
            $i = 0;
            while (true) {
                ++$pulled;
                yield $i;
                ++$i;
            }
        })();

        $lazySeq = LazySeq::fromTraversable($this->hasher, $this->equalizer, $infinite);

        $this->assertSame(0, $lazySeq->first());
        $this->assertSame(1, $lazySeq->cdr()?->first());
        $this->assertLessThan(5, $pulled, 'only the consumed elements are pulled, never the whole iterator');
    }

    public function test_first_returns_first_element(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [10, 20, 30]);

        $this->assertSame(10, $lazySeq->first());
    }

    public function test_first_returns_null_for_empty_sequence(): void
    {
        $lazySeq = new LazySeq(
            $this->hasher,
            $this->equalizer,
            static fn(): null => null,
        );

        $this->assertNull($lazySeq->first());
    }

    public function test_rest_returns_lazy_sequence(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $rest = $lazySeq->rest();

        $this->assertInstanceOf(LazySeq::class, $rest);
        $this->assertSame(2, $rest->first());
    }

    public function test_cdr_returns_lazy_tail_without_realizing_its_head(): void
    {
        $callCount = 0;
        $tail = new LazySeq(
            $this->hasher,
            $this->equalizer,
            static function () use (&$callCount): null {
                ++$callCount;
                return null;
            },
        );

        $head = $tail->cons(1);

        $cdr = $head->cdr();

        self::assertInstanceOf(LazySeqInterface::class, $cdr);
        self::assertSame(0, $callCount, 'cdr must not force the tail');
    }

    public function test_next_seq_returns_cons_not_lazy_seq(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $next = $lazySeq->nextSeq();

        self::assertNotNull($next);
        self::assertInstanceOf(Cons::class, $next);
        self::assertNotInstanceOf(LazySeqInterface::class, $next);
        self::assertSame(2, $next->first());
    }

    public function test_next_seq_counts_its_tail_and_keeps_it_cached(): void
    {
        $pulls = 0;
        $source = static function () use (&$pulls): Generator {
            foreach ([1, 2, 3] as $value) {
                ++$pulls;
                yield $value;
            }
        };
        $lazySeq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $source());

        $next = $lazySeq->nextSeq();

        self::assertNotNull($next);
        self::assertCount(2, $next);
        self::assertCount(2, $next);
        self::assertSame([2, 3], $next->toArray());
        self::assertSame(3, $pulls);
    }

    public function test_next_seq_returns_null_for_single_element_seq(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [42]);

        self::assertNull($lazySeq->nextSeq());
    }

    public function test_rest_keeps_tail_unrealized(): void
    {
        $callCount = 0;
        $tail = new LazySeq(
            $this->hasher,
            $this->equalizer,
            static function () use (&$callCount): null {
                ++$callCount;
                return null;
            },
        );

        $head = $tail->cons(1);

        $rest = $head->rest();

        self::assertFalse($rest->isRealized(), 'rest must not force the tail');
        self::assertSame(0, $callCount);
    }

    public function test_cons_prepends_element(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [2, 3]);

        $consed = $lazySeq->cons(1);

        $this->assertSame(1, $consed->first());
        $this->assertSame([1, 2, 3], $consed->toArray());
    }

    public function test_cons_result_has_no_metadata(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [2, 3])->withMeta($meta);

        $consed = $lazySeq->cons(1);

        $this->assertNull($consed->getMeta());
        $this->assertSame($meta, $lazySeq->getMeta());
    }

    public function test_from_array_puts_metadata_on_the_result_only(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], $meta);

        $this->assertInstanceOf(LazySeq::class, $lazySeq);
        $this->assertSame($meta, $lazySeq->getMeta());
        $this->assertSame([1, 2, 3], $lazySeq->toArray());
        $this->assertNull($lazySeq->cdr()?->getMeta());
        $this->assertNull($lazySeq->rest()->getMeta());
    }

    public function test_from_cons_is_already_realized(): void
    {
        $cell = new Cons($this->hasher, $this->equalizer, 1, LazySeq::empty($this->hasher, $this->equalizer));

        $lazySeq = LazySeq::fromCons($this->hasher, $this->equalizer, $cell);

        $this->assertTrue($lazySeq->isRealized());
        $this->assertSame(1, $lazySeq->first());
        $this->assertSame([1], $lazySeq->toArray());
        $this->assertNull($lazySeq->getMeta());
    }

    public function test_cons_onto_a_cons_has_no_metadata_and_a_realized_tail(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $cell = LazySeq::fromArray($this->hasher, $this->equalizer, [2, 3])?->cons(1)->withMeta($meta);
        $this->assertInstanceOf(Cons::class, $cell);

        $consed = $cell->cons(0);

        $this->assertNull($consed->getMeta());
        $this->assertTrue($consed->rest()->isRealized());
        $this->assertSame([0, 1, 2, 3], $consed->toArray());
    }

    public function test_next_of_a_cons_onto_a_cons_is_that_cons(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $cell = LazySeq::fromArray($this->hasher, $this->equalizer, [2, 3])?->cons(1)->withMeta($meta);
        $this->assertInstanceOf(Cons::class, $cell);

        $next = $cell->cons(0)->nextSeq();

        $this->assertSame($cell, $next);
        $this->assertSame($meta, $next->getMeta());
    }

    public function test_with_meta_on_a_cons_wrapper_puts_the_metadata_on_the_cell(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('b', 2);
        $cell = LazySeq::fromArray($this->hasher, $this->equalizer, [2, 3])?->cons(1);
        $this->assertInstanceOf(Cons::class, $cell);

        $tagged = LazySeq::fromCons($this->hasher, $this->equalizer, $cell)->withMeta($meta);

        $this->assertSame($meta, $tagged->getMeta());
        $this->assertSame($meta, $tagged->realizedCell()?->getMeta());
        $this->assertNull($cell->getMeta());
        $this->assertSame([1, 2, 3], $tagged->toArray());
    }

    public function test_realized_cell_looks_through_a_cons_wrapper(): void
    {
        $cell = LazySeq::fromArray($this->hasher, $this->equalizer, [2])?->cons(1);
        $this->assertInstanceOf(Cons::class, $cell);
        $wrapper = LazySeq::fromCons($this->hasher, $this->equalizer, $cell);
        $lazySeq = new LazySeq($this->hasher, $this->equalizer, static fn(): LazySeq => $wrapper);

        $lazySeq->first();

        $this->assertSame($cell, $lazySeq->realizedCell());
    }

    public function test_next_of_a_lazy_seq_realized_to_a_cons_is_that_cons(): void
    {
        $cell = LazySeq::fromArray($this->hasher, $this->equalizer, [3])?->cons(2);
        $this->assertInstanceOf(Cons::class, $cell);
        $lazySeq = new LazySeq($this->hasher, $this->equalizer, static fn(): Cons => $cell->cons(1));

        $this->assertSame($cell, $lazySeq->nextSeq());
    }

    public function test_realized_cell_does_not_realize(): void
    {
        $cell = LazySeq::fromArray($this->hasher, $this->equalizer, [2])?->cons(1);
        $this->assertInstanceOf(Cons::class, $cell);
        $lazySeq = new LazySeq($this->hasher, $this->equalizer, static fn(): Cons => $cell);

        $this->assertNull($lazySeq->realizedCell());
        $this->assertFalse($lazySeq->isRealized());

        $lazySeq->first();

        $this->assertSame($cell, $lazySeq->realizedCell());
    }

    public function test_to_array_realizes_entire_sequence(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3, 4, 5]);

        $array = $lazySeq->toArray();

        $this->assertSame([1, 2, 3, 4, 5], $array);
    }

    public function test_count_realizes_entire_sequence(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3, 4, 5]);

        $count = $lazySeq->count();

        $this->assertSame(5, $count);
    }

    public function test_iterator_allows_foreach(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $result = [];
        foreach ($lazySeq as $value) {
            $result[] = $value;
        }

        $this->assertSame([1, 2, 3], $result);
    }

    public function test_lazy_evaluation_with_infinite_generator(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $lazySeq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        // Should be able to get first element without infinite loop
        $this->assertSame(0, $lazySeq->first());

        // Should be able to get rest without realizing everything
        $rest = $lazySeq->rest();
        $this->assertSame(1, $rest->first());
    }

    public function test_metadata_support(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $this->assertNotInstanceOf(PersistentMapInterface::class, $lazySeq->getMeta());
    }

    public function test_with_meta_copy_shares_a_generator_with_the_original(): void
    {
        $generator = (static function (): Generator {
            yield 1;
            yield 2;
            yield 3;
        })();
        $original = LazySeq::fromGenerator($this->hasher, $this->equalizer, $generator);
        $copy = $original->withMeta(TypeFactory::getInstance()->persistentMapFromKVs('a', 1));

        $this->assertSame([1, 2, 3], $original->toArray());
        $this->assertSame([1, 2, 3], $copy->toArray());
    }

    public function test_with_meta_copy_realized_first_leaves_the_original_intact(): void
    {
        $generator = (static function (): Generator {
            yield 1;
            yield 2;
        })();
        $original = LazySeq::fromGenerator($this->hasher, $this->equalizer, $generator);
        $copy = $original->withMeta(TypeFactory::getInstance()->persistentMapFromKVs('a', 1));

        $this->assertSame([1, 2], $copy->toArray());
        $this->assertSame([1, 2], $original->toArray());
    }

    public function test_seq_realized_through_a_wrapping_seq_keeps_its_values(): void
    {
        $inner = new LazySeq(
            $this->hasher,
            $this->equalizer,
            fn(): ?LazySeq => LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2]),
        );
        $copy = $inner->withMeta(TypeFactory::getInstance()->persistentMapFromKVs('a', 1));
        $outer = new LazySeq($this->hasher, $this->equalizer, static fn(): LazySeq => $inner);

        $this->assertSame([1, 2], $outer->toArray());
        $this->assertSame([1, 2], $inner->toArray());
        $this->assertSame([1, 2], $copy->toArray());
    }

    public function test_with_meta_copy_runs_the_thunk_once(): void
    {
        $callCount = 0;
        $original = new LazySeq(
            $this->hasher,
            $this->equalizer,
            function () use (&$callCount): ?LazySeq {
                ++$callCount;
                return LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2]);
            },
        );
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $copy = $original->withMeta($meta);
        $copyOfCopy = $copy->withMeta(TypeFactory::getInstance()->persistentMapFromKVs('b', 2));

        $this->assertSame(1, $copyOfCopy->first());
        $this->assertSame(1, $original->first());
        $this->assertSame(1, $copy->first());
        $this->assertSame(1, $callCount);
        $this->assertNull($original->getMeta());
        $this->assertSame($meta, $copy->getMeta());
    }

    public function test_chaining_operations(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3, 4, 5]);

        $result = $lazySeq->rest()->rest()->first();

        $this->assertSame(3, $result);
    }

    public function test_equals_infinite_lazy_seq_to_self(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $lazySeq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        // Must short-circuit on identity and not attempt to realize the infinite sequence.
        $this->assertTrue($lazySeq->equals($lazySeq));
    }

    public function test_equals_finite_lazy_seq_to_self(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $this->assertTrue($lazySeq->equals($lazySeq));
    }

    public function test_equals_finite_lazy_seq_to_structurally_equal_copy(): void
    {
        $a = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);
        $b = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $this->assertTrue($a->equals($b));
    }

    /**
     * Regression test for https://github.com/phel-lang/phel-lang/issues/1286.
     * Comparing an infinite lazy-seq to a finite value (empty vector) must
     * return false without realizing the infinite side.
     */
    public function test_equals_infinite_lazy_seq_to_empty_vector_short_circuits(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $lazySeq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        $this->assertFalse($lazySeq->equals(TypeFactory::getInstance()->persistentVectorFromArray([])));
    }

    /**
     * Regression test for https://github.com/phel-lang/phel-lang/issues/1286.
     * Comparing an infinite lazy-seq to a short finite vector must return
     * false after pulling only as many elements as the finite side has +1.
     */
    public function test_equals_infinite_lazy_seq_to_finite_vector_short_circuits(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $lazySeq = LazySeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        $this->assertFalse($lazySeq->equals(TypeFactory::getInstance()->persistentVectorFromArray([0, 1, 2])));
    }

    public function test_equals_finite_lazy_seq_to_matching_vector_but_not_array(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $this->assertTrue($lazySeq->equals(TypeFactory::getInstance()->persistentVectorFromArray([1, 2, 3])));
        $this->assertFalse($lazySeq->equals([1, 2, 3]));
    }

    public function test_equals_returns_false_for_non_iterable(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3]);

        $this->assertFalse($lazySeq->equals(42));
        $this->assertFalse($lazySeq->equals('string'));
        $this->assertFalse($lazySeq->equals(null));
    }

    public function test_realizes_lazily_on_demand(): void
    {
        $values = [1, 2, 3, 4, 5];
        $accessCount = 0;

        $lazySeq = new LazySeq(
            $this->hasher,
            $this->equalizer,
            function () use ($values, &$accessCount): ?LazySeq {
                ++$accessCount;
                return LazySeq::fromArray($this->hasher, $this->equalizer, $values);
            },
        );

        $this->assertSame(0, $accessCount, 'Should not realize until accessed');

        $lazySeq->first();
        $this->assertSame(1, $accessCount, 'Should realize on first access');

        $lazySeq->first();
        $this->assertSame(1, $accessCount, 'Should use cached value');
    }

    /**
     * Regression for the int->float overflow in the `31 * $hash + ...`
     * accumulator: hashing a long lazy seq must return a stable int instead
     * of overflowing to a float and throwing a TypeError on the `: int`
     * return.
     */
    public function test_hash_large_lazy_seq_returns_stable_int(): void
    {
        $lazySeq = LazySeq::fromArray($this->hasher, $this->equalizer, range(0, 999));

        $hash = $lazySeq->hash();

        $this->assertIsInt($hash);
        $this->assertSame($hash, $lazySeq->hash());
    }

    /**
     * `(lazy-seq 5)` splices the body verbatim, so the thunk can return a
     * scalar. That used to hit the `: ?SeqInterface` return type of the
     * private realization step and leak a PHP TypeError naming an internal
     * method.
     */
    public function test_realizing_a_non_seq_value_reports_a_domain_error(): void
    {
        $lazySeq = new LazySeq($this->hasher, $this->equalizer, static fn(): int => 5);

        $this->expectException(NotASeqException::class);
        $this->expectExceptionMessage("Don't know how to create a seq from: int");

        $lazySeq->first();
    }

    public function test_realizing_a_non_seq_value_fails_the_same_way_on_every_access(): void
    {
        $lazySeq = new LazySeq($this->hasher, $this->equalizer, static fn(): int => 5);

        foreach (['first', 'second'] as $attempt) {
            try {
                $lazySeq->toArray();
                self::fail(sprintf('Expected a NotASeqException on the %s access', $attempt));
            } catch (NotASeqException $e) {
                self::assertSame("Don't know how to create a seq from: int", $e->getMessage());
            }
        }
    }

    public function test_realizing_a_nil_body_still_yields_an_empty_seq(): void
    {
        $lazySeq = new LazySeq($this->hasher, $this->equalizer, static fn(): null => null);

        self::assertSame([], $lazySeq->toArray());
        self::assertNull($lazySeq->first());
    }

    private function largestPeakRisePerStep(?LazySeqInterface $seq): int
    {
        // The first step loads classes, which allocates on its own.
        $seq = $seq?->cdr();
        // Collecting what earlier tests left allocates too, in whichever step triggers it.
        gc_collect_cycles();
        $largest = 0;
        for ($step = 0; $step < 200 && $seq instanceof LazySeqInterface; ++$step) {
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $seq = $seq->cdr();
            $largest = max($largest, memory_get_peak_usage() - $before);
        }

        return $largest;
    }
}

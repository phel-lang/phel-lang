<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections;

use Closure;
use Generator;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\Map\MapEntry;
use Phel\Lang\Collections\Queue\PersistentQueue;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\Collections\Vector\PersistentVector;
use Phel\Lang\Eduction;
use Phel\Lang\EqualsInterface;
use Phel\Lang\TypeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function count;

final class SequentialEqualityTest extends TestCase
{
    /**
     * @return array<string, Closure(list<mixed>): EqualsInterface>
     */
    public static function shapes(): array
    {
        return [
            'vector' => static fn(array $xs): EqualsInterface => TypeFactory::getInstance()->persistentVectorFromArray($xs),
            'subvector' => static fn(array $xs): EqualsInterface => TypeFactory::getInstance()
                ->persistentVectorFromArray([0, ...$xs, 0])
                ->slice(1, count($xs)),
            'list' => static fn(array $xs): EqualsInterface => TypeFactory::getInstance()->persistentListFromArray($xs),
            'lazy-seq' => self::lazySeq(...),
            'chunked-seq' => static function (array $xs): EqualsInterface {
                $factory = TypeFactory::getInstance();
                $seq = ChunkedSeq::fromArray($factory->getHasher(), $factory->getEqualizer(), $xs, 32);
                self::assertNotNull($seq);

                return $seq;
            },
            'cons' => static function (array $xs): EqualsInterface {
                $factory = TypeFactory::getInstance();
                $rest = LazySeq::fromArray($factory->getHasher(), $factory->getEqualizer(), array_slice($xs, 1))
                    ?? LazySeq::empty($factory->getHasher(), $factory->getEqualizer());

                return new Cons($factory->getHasher(), $factory->getEqualizer(), $xs[0], $rest);
            },
            'queue' => static fn(array $xs): EqualsInterface => TypeFactory::getInstance()->persistentQueueFromArray($xs),
            'map-entry' => static fn(array $xs): EqualsInterface => MapEntry::create($xs[0], $xs[1]),
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePairs(): iterable
    {
        $names = array_keys(self::shapes());
        foreach ($names as $left) {
            foreach ($names as $right) {
                yield $left . ' = ' . $right => [$left, $right];
            }
        }
    }

    #[DataProvider('providePairs')]
    public function test_equal_elements_are_equal_both_ways_with_equal_hashes(string $left, string $right): void
    {
        $shapes = self::shapes();
        $a = $shapes[$left]([1, 2]);
        $b = $shapes[$right]([1, 2]);
        $equalizer = TypeFactory::getInstance()->getEqualizer();

        self::assertTrue($a->equals($b));
        self::assertTrue($b->equals($a));
        self::assertTrue($equalizer->equals($a, $b));
        self::assertTrue($equalizer->equals($b, $a));
        self::assertSame(TypeFactory::getInstance()->getHasher()->hash($a), TypeFactory::getInstance()->getHasher()->hash($b));
    }

    #[DataProvider('providePairs')]
    public function test_different_elements_are_unequal_both_ways(string $left, string $right): void
    {
        $shapes = self::shapes();
        $a = $shapes[$left]([1, 2]);
        $b = $shapes[$right]([1, 3]);

        self::assertFalse($a->equals($b));
        self::assertFalse($b->equals($a));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideShapesWithoutEntry(): iterable
    {
        foreach (array_keys(self::shapes()) as $name) {
            if ($name !== 'map-entry') {
                yield $name => [$name];
            }
        }
    }

    #[DataProvider('provideShapesWithoutEntry')]
    public function test_a_longer_or_shorter_sequential_is_unequal(string $name): void
    {
        $shape = self::shapes()[$name];
        $vector = TypeFactory::getInstance()->persistentVectorFromArray([1, 2]);

        self::assertFalse($shape([1, 2, 3])->equals($vector));
        self::assertFalse($vector->equals($shape([1, 2, 3])));
        self::assertFalse($shape([1])->equals($vector));
        self::assertFalse($vector->equals($shape([1])));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideNonSequentials(): iterable
    {
        $factory = TypeFactory::getInstance();
        foreach (array_keys(self::shapes()) as $name) {
            yield $name . ' vs set' => [$name, $factory->persistentHashSetFromArray([1, 2])];
            yield $name . ' vs sorted set' => [$name, $factory->persistentSortedSetFromArray([1, 2])];
            yield $name . ' vs map' => [$name, $factory->persistentMapFromKVs(1, 2)];
            yield $name . ' vs map with matching values' => [$name, $factory->persistentMapFromKVs('a', 1, 'b', 2)];
            yield $name . ' vs php array' => [$name, [1, 2]];
            yield $name . ' vs string' => [$name, '12'];
            yield $name . ' vs nil' => [$name, null];
        }
    }

    #[DataProvider('provideNonSequentials')]
    public function test_never_equals_a_non_sequential(string $name, mixed $other): void
    {
        $value = self::shapes()[$name]([1, 2]);
        $equalizer = TypeFactory::getInstance()->getEqualizer();

        self::assertFalse($value->equals($other));
        self::assertFalse($equalizer->equals($value, $other));
        self::assertFalse($equalizer->equals($other, $value));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function provideIsSequential(): iterable
    {
        $factory = TypeFactory::getInstance();
        $shapes = self::shapes();
        foreach ($shapes as $name => $build) {
            yield $name => [$build([1, 2]), true];
        }

        yield 'empty list' => [$factory->persistentListFromArray([]), true];
        yield 'empty vector' => [$factory->persistentVectorFromArray([]), true];
        yield 'empty queue' => [$factory->persistentQueueFromArray([]), true];
        yield 'eduction' => [new Eduction(static fn(callable $step): callable => $step, [1, 2]), true];
        yield 'set' => [$factory->persistentHashSetFromArray([1]), false];
        yield 'map' => [$factory->persistentMapFromKVs(1, 2), false];
        yield 'sorted map' => [$factory->persistentSortedMapFromArray([1, 2]), false];
        yield 'php array' => [[1, 2], false];
        yield 'string' => ['ab', false];
        yield 'nil' => [null, false];
    }

    #[DataProvider('provideIsSequential')]
    public function test_is_sequential(mixed $value, bool $expected): void
    {
        self::assertSame($expected, SequentialEquality::isSequential($value));
    }

    public function test_an_eduction_equals_and_hashes_like_a_vector(): void
    {
        $factory = TypeFactory::getInstance();
        $eduction = new Eduction(static fn(callable $step): callable => $step, [1, 2]);
        $vector = $factory->persistentVectorFromArray([1, 2]);
        $equalizer = $factory->getEqualizer();

        self::assertTrue($equalizer->equals($eduction, $vector));
        self::assertTrue($equalizer->equals($vector, $eduction));
        self::assertTrue($equalizer->equals($eduction, new Eduction(static fn(callable $step): callable => $step, [1, 2])));
        self::assertFalse($equalizer->equals($eduction, $factory->persistentVectorFromArray([1, 3])));
        self::assertSame($vector->hash(), $factory->getHasher()->hash($eduction));
    }

    public function test_infinite_seq_against_finite_vector_pulls_a_bounded_number_of_elements(): void
    {
        $pulled = 0;
        $infinite = $this->countingInfiniteSeq($pulled);
        $vector = TypeFactory::getInstance()->persistentVectorFromArray([0, 1, 2]);

        self::assertFalse($vector->equals($infinite));
        self::assertFalse($infinite->equals($vector));
        self::assertLessThanOrEqual(8, $pulled);
    }

    public function test_infinite_cons_against_finite_vector_terminates(): void
    {
        $pulled = 0;
        $cons = $this->countingInfiniteSeq($pulled)->nextSeq();
        self::assertInstanceOf(Cons::class, $cons);
        $vector = TypeFactory::getInstance()->persistentVectorFromArray([1, 2]);
        $equalizer = TypeFactory::getInstance()->getEqualizer();

        self::assertFalse($equalizer->equals($vector, $cons));
        self::assertFalse($equalizer->equals($cons, $vector));
        self::assertLessThanOrEqual(8, $pulled);
    }

    public function test_counted_sides_of_different_size_compare_no_element(): void
    {
        $factory = TypeFactory::getInstance();
        $counting = new CountingEqualizer();
        $queue = PersistentQueue::fromArray($factory->getHasher(), $counting, [1, 2, 3]);
        $vector = PersistentVector::fromArray($factory->getHasher(), $counting, [1, 2]);

        self::assertFalse($queue->equals($vector));
        self::assertFalse($queue->equals(MapEntry::create(1, 2)));
        self::assertFalse($vector->equals($factory->persistentListFromArray([1, 2, 3])));
        self::assertSame(0, $counting->calls);
    }

    /**
     * @param list<mixed> $xs
     */
    private static function lazySeq(array $xs): LazySeq
    {
        $factory = TypeFactory::getInstance();
        $seq = LazySeq::fromArray($factory->getHasher(), $factory->getEqualizer(), $xs);
        self::assertNotNull($seq);

        return $seq;
    }

    private function countingInfiniteSeq(int &$pulled): LazySeq
    {
        $generator = (static function () use (&$pulled): Generator {
            $i = 0;
            while (true) {
                ++$pulled;
                yield $i++;
            }
        })();
        $factory = TypeFactory::getInstance();

        return LazySeq::fromGenerator($factory->getHasher(), $factory->getEqualizer(), $generator);
    }
}

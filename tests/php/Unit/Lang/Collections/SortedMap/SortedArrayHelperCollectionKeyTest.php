<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\SortedMap;

use InvalidArgumentException;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\SortedMap\PersistentSortedMap;
use Phel\Lang\Collections\SortedMap\SortedArrayHelper;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use Phel\Lang\Keyword;
use Phel\Lang\TypeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function count;
use function is_array;
use function is_int;
use function is_string;
use function preg_replace;

final class SortedArrayHelperCollectionKeyTest extends TestCase
{
    /**
     * Keywords are written as `:name` strings. Within a family a number never
     * meets a string or a keyword at the same position: those pairs have no
     * order and throw (#4125).
     */
    private const array FAMILIES = [
        'flat' => [[], [1], [1, 2], [1, 2, 3], [1, 3], [2], [0, 5, 5, 5]],
        'flat strings' => [[], ['a'], ['a', 'b'], ['b'], ['b', 'a']],
        'nested first' => [[], [[]], [[1, 2]], [[1, 2], 3], [[1, 3]], [[1], 3], [[1]]],
        'nested deep' => [[], [1, []], [1, [2]], [1, [2, [3]]], [1, [2, [4]]], [1, [2, [3, 1]]]],
        'mixed positions' => [[], [1], [2], [[5]], [[1]], [1, [2]], [1, 2], [[5], 1]],
        'strings and collections' => [[], ['a'], ['a', [1]], ['[5]'], [['c']], [['a'], 'b']],
        'names' => [[], [':a'], [':b'], [[5]], [[1]], [':a', [1]], [':a', ':b'], [':b', [':a']]],
    ];

    private TypeFactory $types;

    protected function setUp(): void
    {
        $this->types = new TypeFactory(new Hasher(), new Equalizer());
    }

    public function test_hashed_list_equals_a_fresh_list(): void
    {
        $a = $this->types->persistentListFromArray([1, 2, 3]);
        $b = $this->types->persistentListFromArray([1, 2, 3]);
        $a->hash();

        self::assertSame(0, SortedArrayHelper::defaultCompare($a, $b));
        self::assertSame(0, SortedArrayHelper::defaultCompare($b, $a));
    }

    public function test_hashed_vector_equals_a_fresh_vector(): void
    {
        $a = $this->types->persistentVectorFromArray([1, 2, 3]);
        $b = $this->types->persistentVectorFromArray([1, 2, 3]);
        $a->hash();

        self::assertSame(0, SortedArrayHelper::defaultCompare($a, $b));
        self::assertSame(0, SortedArrayHelper::defaultCompare($b, $a));
    }

    public function test_equal_vector_and_list_compare_equal(): void
    {
        $vector = $this->types->persistentVectorFromArray([1, 2, 3]);
        $list = $this->types->persistentListFromArray([1, 2, 3]);

        self::assertTrue($vector->equals($list));
        self::assertSame(0, SortedArrayHelper::defaultCompare($vector, $list));
        self::assertSame(0, SortedArrayHelper::defaultCompare($list, $vector));
    }

    public function test_a_shorter_prefix_sorts_first(): void
    {
        $short = $this->types->persistentListFromArray([1, 2]);
        $long = $this->types->persistentListFromArray([1, 2, 3]);

        self::assertSame(-1, SortedArrayHelper::defaultCompare($short, $long));
        self::assertSame(1, SortedArrayHelper::defaultCompare($long, $short));
    }

    public function test_sorted_map_finds_an_equal_list_key_after_hash(): void
    {
        $a = $this->types->persistentListFromArray([1, 2, 3]);
        $b = $this->types->persistentListFromArray([1, 2, 3]);
        $a->hash();

        $map = PersistentSortedMap::empty(new Hasher(), new Equalizer())->put($a, Keyword::create('v'));

        self::assertSame(Keyword::create('v'), $map->find($b));
        self::assertCount(1, $map->put($b, Keyword::create('w')));
    }

    public function test_a_long_list_key_is_walked_without_recursion(): void
    {
        $values = range(1, 100_000);
        $a = $this->types->persistentListFromArray($values);
        $b = $this->types->persistentListFromArray($values);
        $values[99_999] = 0;
        $smaller = $this->types->persistentListFromArray($values);
        $a->hash();

        self::assertSame(0, SortedArrayHelper::defaultCompare($a, $b));
        self::assertSame(1, SortedArrayHelper::defaultCompare($b, $smaller));
        self::assertSame(-1, SortedArrayHelper::defaultCompare($smaller, $a));
    }

    /**
     * @param list<list<mixed>> $values
     */
    #[DataProvider('provideFamilies')]
    public function test_collection_keys_follow_a_consistent_total_order(array $values): void
    {
        /** @var list<array{int, mixed}> $keys */
        $keys = [];
        foreach ($values as $index => $value) {
            foreach ($this->representations($value) as $key) {
                $keys[] = [$index, $key];
            }
        }

        $sign = static fn(int $c): int => $c <=> 0;
        $cmp = [];
        foreach ($keys as $i => [$valueA, $a]) {
            foreach ($keys as $j => [$valueB, $b]) {
                $c = SortedArrayHelper::defaultCompare($a, $b);
                $cmp[$i][$j] = $c;
                $expected = $sign(self::referenceCompare($values[$valueA], $values[$valueB]));
                self::assertSame($expected, $sign($c), "keys {$i} and {$j}");
            }
        }

        $this->assertConsistentOrder($cmp);
    }

    public function test_a_collection_key_sorts_after_a_string(): void
    {
        $vector = $this->types->persistentVectorFromArray([1]);
        $list = $this->types->persistentListFromArray([1]);

        foreach ([$vector, $list] as $key) {
            self::assertSame(1, SortedArrayHelper::defaultCompare($key, 'A'));
            self::assertSame(-1, SortedArrayHelper::defaultCompare('A', $key));
        }
    }

    /**
     * Pairs where neither side is sequential follow the kind rules of
     * `compare` (#4125): numbers by exact value, equal maps or sets as 0, and
     * any other pair of kinds throws, in both argument orders.
     *
     * @param int|string $expected the sign of compare(a, b), or the message it throws
     */
    #[DataProvider('provideNonSequentialPairs')]
    public function test_a_non_sequential_pair_follows_the_kind_rules(mixed $a, mixed $b, int|string $expected): void
    {
        if (is_int($expected)) {
            self::assertSame($expected, SortedArrayHelper::defaultCompare($a, $b) <=> 0);
            self::assertSame(-$expected, SortedArrayHelper::defaultCompare($b, $a) <=> 0);

            return;
        }

        foreach ([[$a, $b], [$b, $a]] as $index => [$left, $right]) {
            try {
                SortedArrayHelper::defaultCompare($left, $right);
                self::fail('expected the pair to throw');
            } catch (InvalidArgumentException $e) {
                self::assertSame($index === 0 ? $expected : $this->swapKinds($expected), $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{mixed, mixed, int|string}>
     */
    public static function provideNonSequentialPairs(): iterable
    {
        $types = new TypeFactory();
        $map = $types->persistentMapFromArray([Keyword::create('a'), 1]);
        $hashedMap = $types->persistentMapFromArray([Keyword::create('a'), 1]);
        $hashedMap->hash();

        yield 'BigInt and int' => [BigInt::fromInt(42), 1, 1];
        yield 'BigInt and equal int' => [BigInt::fromInt(42), 42, 0];
        yield 'BigInt and float' => [BigInt::fromInt(42), 1.5, 1];
        yield 'map and string' => [$map, 'A', 'Cannot compare :map with :string'];
        yield 'map and int' => [$map, 1, 'Cannot compare :map with :number'];
        yield 'equal maps, one hashed' => [$map, $hashedMap, 0];
        yield 'set and set' => [$types->persistentHashSetFromArray([1]), $types->persistentHashSetFromArray([2]), 'Cannot compare :set with :set'];
        yield 'keyword and int' => [Keyword::create('a'), 1, 'Cannot compare :keyword with :number'];
        yield 'keyword and string' => [Keyword::create('a'), 'a', 'Cannot compare :keyword with :string'];
        yield 'keyword and keyword' => [Keyword::create('a'), Keyword::create('b'), -1];
        yield 'bool and int' => [true, 2, 'Cannot compare :bool with :number'];
        yield 'NaN and BigInt' => [NAN, BigInt::fromInt(1), 1];
    }

    /**
     * @return iterable<string, array{list<list<mixed>>}>
     */
    public static function provideFamilies(): iterable
    {
        foreach (self::FAMILIES as $name => $values) {
            yield $name => [$values];
        }
    }

    /**
     * @param array<int, array<int, int>> $cmp
     */
    private function assertConsistentOrder(array $cmp): void
    {
        $sign = static fn(int $c): int => $c <=> 0;
        $n = count($cmp);
        for ($i = 0; $i < $n; ++$i) {
            for ($j = 0; $j < $n; ++$j) {
                self::assertSame(-$sign($cmp[$j][$i]), $sign($cmp[$i][$j]), "antisymmetry of {$i} and {$j}");
                for ($k = 0; $k < $n; ++$k) {
                    if ($cmp[$i][$j] <= 0 && $cmp[$j][$k] <= 0) {
                        self::assertLessThanOrEqual(0, $cmp[$i][$k], "transitivity of {$i}, {$j}, {$k}");
                    }
                }
            }
        }
    }

    /**
     * Each value built by several routes and left in several internal states.
     *
     * @param list<mixed> $value
     *
     * @return list<mixed>
     */
    private function representations(array $value): array
    {
        $vector = $this->types->persistentVectorFromArray($this->build($value, 'vector'));
        $hashedVector = $this->types->persistentVectorFromArray($this->build($value, 'vector'));
        $hashedVector->hash();

        $conjVector = $this->types->persistentVectorFromArray([]);
        foreach ($this->build($value, 'list') as $element) {
            $conjVector = $conjVector->append($element);
        }

        $list = $this->types->persistentListFromArray($this->build($value, 'list'));
        $hashedList = $this->types->persistentListFromArray($this->build($value, 'vector'));
        $hashedList->hash();

        $restored = unserialize(serialize($hashedList));

        $result = [$vector, $hashedVector, $conjVector, $list, $hashedList, $restored];

        $lazy = LazySeq::fromArray(new Hasher(), new Equalizer(), $this->build($value, 'list'));
        if ($lazy instanceof LazySeq) {
            $result[] = $lazy;
        }

        return $result;
    }

    /**
     * @param list<mixed> $value
     *
     * @return list<mixed>
     */
    private function build(array $value, string $nested): array
    {
        $result = [];
        foreach ($value as $element) {
            if (is_string($element) && str_starts_with($element, ':')) {
                $element = Keyword::create(substr($element, 1));
            } elseif (is_array($element)) {
                $inner = $this->build($element, $nested === 'vector' ? 'list' : 'vector');
                $element = $nested === 'vector'
                    ? $this->types->persistentVectorFromArray($inner)
                    : $this->types->persistentListFromArray($inner);
                $element->hash();
            }

            $result[] = $element;
        }

        return $result;
    }

    private function swapKinds(string $message): string
    {
        return preg_replace('/^Cannot compare (:\\w+) with (:\\w+)$/', 'Cannot compare $2 with $1', $message) ?? $message;
    }

    private static function referenceCompare(mixed $a, mixed $b): int
    {
        if (is_array($a) !== is_array($b)) {
            return is_array($a) ? 1 : -1;
        }

        if (!is_array($a)) {
            return $a <=> $b;
        }

        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; ++$i) {
            $c = self::referenceCompare($a[$i], $b[$i]);
            if ($c !== 0) {
                return $c;
            }
        }

        return count($a) <=> count($b);
    }
}

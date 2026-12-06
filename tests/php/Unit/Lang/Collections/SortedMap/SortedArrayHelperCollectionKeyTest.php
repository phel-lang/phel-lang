<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\SortedMap;

use Phel\Lang\BigInt;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SortedMap\PersistentSortedMap;
use Phel\Lang\Collections\SortedMap\SortedArrayHelper;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\TypeFactory;
use PhelTest\Unit\Lang\Collections\Struct\MungedFieldStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function count;
use function is_array;
use function is_string;

final class SortedArrayHelperCollectionKeyTest extends TestCase
{
    /**
     * Keywords are written as `:name` strings. Within a family a keyword and a
     * number never meet at the same position: that order predates collection keys.
     */
    private const array FAMILIES = [
        'flat' => [[], [1], [1, 2], [1, 2, 3], [1, 3], [2], [0, 5, 5, 5], ['a'], ['a', 'b']],
        'nested first' => [[], [[]], [[1, 2]], [[1, 2], 3], [[1, 3]], [[1], 3], [[1]]],
        'nested deep' => [[], [1, []], [1, [2]], [1, [2, [3]]], [1, [2, [4]]], [1, [2, [3, 1]]]],
        'mixed positions' => [[], [1], [2], [[5]], [[1]], [1, [2]], [1, 2], [[5], 1], ['a'], ['a', [1]], ['[5]']],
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

    public function test_number_objects_compare_by_value(): void
    {
        $big = BigInt::fromInt(42);

        self::assertSame(-1, SortedArrayHelper::defaultCompare(1, $big));
        self::assertSame(1, SortedArrayHelper::defaultCompare($big, 1));
        self::assertSame(0, SortedArrayHelper::defaultCompare(42, $big));
        self::assertSame(-1, SortedArrayHelper::defaultCompare(Ratio::create(1, 2), 1));
        self::assertSame(1, SortedArrayHelper::defaultCompare(NAN, $big));
        self::assertSame(-1, SortedArrayHelper::defaultCompare($big, NAN));

        $vector = $this->types->persistentVectorFromArray([1]);
        $list = $this->types->persistentListFromArray([$big]);
        self::assertSame(-1, SortedArrayHelper::defaultCompare($vector, $list));
        self::assertSame(1, SortedArrayHelper::defaultCompare($list, $vector));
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

    public function test_maps_sets_and_structs_follow_a_consistent_order(): void
    {
        /** @var list<array{int, mixed}> $keys */
        $keys = [];
        foreach ($this->unorderedValues() as $id => $representations) {
            foreach ($representations as $key) {
                $keys[] = [$id, $key];
            }
        }

        $cmp = [];
        foreach ($keys as $i => [$idA, $a]) {
            foreach ($keys as $j => [$idB, $b]) {
                $c = SortedArrayHelper::defaultCompare($a, $b);
                $cmp[$i][$j] = $c;
                if ($idA === $idB) {
                    self::assertSame(0, $c, "equal keys {$i} and {$j}");
                } else {
                    self::assertNotSame(0, $c, "unequal keys {$i} and {$j}");
                }
            }
        }

        $this->assertConsistentOrder($cmp);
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
     * Each value, keyed by an id equal values share, in several internal states:
     * fresh, hashed, built by another route and restored from `serialize`.
     *
     * @return array<int, list<mixed>>
     */
    private function unorderedValues(): array
    {
        $kw = static fn(string $name): Keyword => Keyword::create($name);
        $map = fn(array $kvs): array => $this->states(
            fn(): PersistentMapInterface => $this->types->persistentMapFromArray($kvs),
            function () use ($kvs): PersistentMapInterface {
                $map = $this->types->persistentMapFromArray([]);
                for ($i = count($kvs) - 2; $i >= 0; $i -= 2) {
                    $map = $map->put($kvs[$i], $kvs[$i + 1]);
                }

                return $map;
            },
        );
        $set = fn(array $values): array => $this->states(
            fn(): PersistentHashSetInterface => $this->types->persistentHashSetFromArray($values),
            fn(): PersistentHashSetInterface => $this->types->persistentHashSetFromArray(array_reverse($values)),
        );
        $struct = fn(int $c): array => $this->states(
            static fn(): MungedFieldStruct => new MungedFieldStruct(1, 2, $c),
            static fn(): MungedFieldStruct => new MungedFieldStruct(1, 2, $c),
        );
        $wide = [];
        for ($i = 0; $i < 12; ++$i) {
            $wide[] = $kw('k' . $i);
            $wide[] = $i;
        }

        $nested = fn(callable $element): array => array_merge(
            ...array_map(
                fn($e): array => [
                    $this->types->persistentVectorFromArray([$e]),
                    $this->types->persistentListFromArray([$e]),
                ],
                $element(),
            ),
        );

        return [
            0 => $map([$kw('a'), 1]),
            1 => $map([$kw('a'), 2]),
            2 => $map([$kw('b'), 1]),
            3 => $map([$kw('a'), 1, $kw('b'), 2]),
            4 => $map($wide),
            5 => $set([1, 2]),
            6 => $set([1, 3]),
            7 => $set([]),
            8 => $struct(3),
            9 => $struct(4),
            10 => $map([]),
            11 => $nested(static fn(): array => $map([$kw('a'), 1])),
            12 => $nested(static fn(): array => $set([1, 2])),
            13 => $nested(static fn(): array => $struct(3)),
            14 => $nested(static fn(): array => $map([$kw('a'), 2])),
            15 => $map([1, $kw('a')]),
            16 => $map([$kw('my-field'), 1, $kw('ok?'), 2, $kw('this'), 3]),
            17 => $map([1, 1, 2, 2]),
            18 => $map([$kw('a'), $kw('a')]),
        ];
    }

    /**
     * @param callable(): object $build
     * @param callable(): object $otherRoute
     *
     * @return list<object>
     */
    private function states(callable $build, callable $otherRoute): array
    {
        $hashed = $build();
        $hashed->hash();

        return [$build(), $hashed, $otherRoute(), unserialize(serialize($hashed))];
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

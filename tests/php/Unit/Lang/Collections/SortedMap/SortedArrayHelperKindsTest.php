<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\SortedMap;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Phel\Lang\Atom;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\Collections\SortedMap\SortedArrayHelper;
use Phel\Lang\Delay;
use Phel\Lang\Equalizer;
use Phel\Lang\ExceptionInfo;
use Phel\Lang\Keyword;
use Phel\Lang\PhelType;
use Phel\Lang\PhelVar;
use Phel\Lang\Ratio;
use Phel\Lang\Symbol;
use Phel\Lang\TypeFactory;
use Phel\Lang\UUID;
use Phel\Lang\Volatile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RoundingMode;
use stdClass;

use function count;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function serialize;
use function sprintf;

use function unserialize;

use const INF;
use const NAN;

/**
 * The default comparator of sorted maps and sets orders two keys of the same
 * kind and refuses two keys of different kinds, as `compare` does (#4125).
 * `nil` sorts first, and a sequential key sorts after every other kind (#4111).
 */
final class SortedArrayHelperKindsTest extends TestCase
{
    public function test_the_order_is_consistent_over_every_kind(): void
    {
        $sample = $this->sample();
        $equalizer = new Equalizer();

        /** @var array<int, array<int, int|null>> $cmp null when the pair is refused */
        $cmp = [];
        foreach ($sample as $i => $a) {
            foreach ($sample as $j => $b) {
                try {
                    $cmp[$i][$j] = SortedArrayHelper::defaultCompare($a, $b) <=> 0;
                } catch (InvalidArgumentException $e) {
                    $cmp[$i][$j] = null;
                    self::assertSame($this->refusal($a, $b), $e->getMessage(), sprintf('message of %d and %d', $i, $j));
                }
            }
        }

        foreach ($sample as $i => $a) {
            foreach ($sample as $j => $b) {
                $pair = sprintf('keys %d and %d', $i, $j);
                $c = $cmp[$i][$j];

                self::assertSame($this->refusal($a, $b) === null, $c !== null, $pair . ' acceptance');
                if ($c === null) {
                    continue;
                }

                self::assertSame(-$c, $cmp[$j][$i], $pair . ' antisymmetry');

                if ($equalizer->equals($a, $b)) {
                    self::assertSame(0, $c, $pair . ' are = but do not compare 0');
                }

                if ($c === 0) {
                    self::assertSame($cmp[$i], $cmp[$j], $pair . ' compare 0 but differ against a third key');
                }

                foreach ($cmp[$j] as $k => $d) {
                    $e = $cmp[$i][$k];
                    if ($c <= 0 && $d !== null && $d <= 0 && $e !== null) {
                        self::assertLessThanOrEqual(min($c, $d), $e, sprintf('transitivity of %d, %d, %d', $i, $j, $k));
                    }
                }
            }
        }
    }

    /**
     * Two strings, and the names and namespaces of keywords and symbols, compare
     * by bytes, as `strcmp` does: never as numbers (#4148).
     *
     * @param -1|1 $expected
     */
    #[DataProvider('provideStringsAndNames')]
    public function test_strings_and_names_compare_by_bytes(mixed $a, mixed $b, int $expected): void
    {
        self::assertSame($expected, SortedArrayHelper::defaultCompare($a, $b) <=> 0);
        self::assertSame(-$expected, SortedArrayHelper::defaultCompare($b, $a) <=> 0);
    }

    /**
     * @return iterable<string, array{mixed, mixed, -1|1}>
     */
    public static function provideStringsAndNames(): iterable
    {
        yield 'numeric strings by bytes' => ['10', '9', -1];
        yield 'strings of equal value' => ['10', '1e1', -1];
        yield 'a decimal and an int string' => ['1', '1.0', -1];
        yield 'a leading space' => [' 1', '1', -1];
        yield 'a letter after a digit' => ['1a', '10', 1];
        yield 'keyword names' => [Keyword::create('10'), Keyword::create('1e1'), -1];
        yield 'keyword namespaces' => [Keyword::create('a', '10'), Keyword::create('a', '1e1'), -1];
        yield 'symbol names' => [Symbol::create('10'), Symbol::create('1e1'), -1];
        yield 'symbol namespaces' => [Symbol::create('10/a'), Symbol::create('9/a'), -1];
        yield 'UUIDs by their string' => [UUID::fromString('00000000-0000-0000-0000-00000000000a'), UUID::fromString('00000000-0000-0000-0000-00000000000b'), -1];
    }

    /**
     * @param list<mixed> $keys in the order a sorted set must keep them
     */
    #[DataProvider('provideOrderedKeys')]
    public function test_a_sorted_set_keeps_every_key_in_order(array $keys): void
    {
        $types = TypeFactory::getInstance();

        foreach ([$keys, array_reverse($keys)] as $insertionOrder) {
            $set = $types->persistentSortedSetFromArray($insertionOrder);

            self::assertCount(count($keys), $set);
            self::assertSame(array_map($this->describe(...), $keys), array_map($this->describe(...), iterator_to_array($set, false)));
        }
    }

    /**
     * @return iterable<string, array{list<mixed>}>
     */
    public static function provideOrderedKeys(): iterable
    {
        yield 'nil before false' => [[null, false, true]];
        yield 'nil before zero' => [[null, 0, 1]];
        yield 'nil before the empty string' => [[null, '', 'a']];
        yield 'int and BigInt by value' => [[1, BigInt::fromInt(42)]];
        yield 'float below a BigInt above 2^53' => [[9007199254740992.0, BigInt::fromString('9007199254740993')]];
        yield 'decimals around 1/3' => [[BigDecimal::fromString('0.33333333333333332'), BigDecimal::fromString('0.33333333333333333'), Ratio::create(1, 3)]];
        yield 'NaN last' => [[-INF, 1, INF, NAN]];
        yield 'names without a namespace first' => [[Keyword::create('b'), Keyword::create('z', 'a'), Keyword::create('a', 'b')]];
        yield 'symbols without a namespace first' => [[Symbol::create('b'), Symbol::create('a/z')]];
        yield 'a vector after a number' => [[1, TypeFactory::getInstance()->persistentVectorFromArray([1])]];
    }

    /**
     * @param list<mixed> $keys  keys of one kind, in order
     * @param mixed       $probe a key `=` or numerically equal to `$keys[$index]`, built another way
     */
    #[DataProvider('provideEqualKeysOfAnotherShape')]
    public function test_a_key_is_found_replaced_and_removed_through_an_equal_key_of_another_shape(array $keys, int $index, mixed $probe): void
    {
        $types = TypeFactory::getInstance();

        foreach ([$keys, array_reverse($keys)] as $insertionOrder) {
            $kvs = [];
            foreach ($insertionOrder as $key) {
                $kvs[] = $key;
                $kvs[] = 'v';
            }

            $map = $types->persistentSortedMapFromArray($kvs);
            $set = $types->persistentSortedSetFromArray($insertionOrder);

            self::assertTrue($set->contains($probe));
            self::assertSame('v', $map->find($probe));

            $replaced = $map->put($probe, 'w');
            self::assertCount(count($keys), $replaced);
            self::assertSame('w', $replaced->find($keys[$index]));

            $removed = $map->remove($probe);
            self::assertCount(count($keys) - 1, $removed);
            self::assertFalse($removed->contains($keys[$index]));
            self::assertCount(count($keys) - 1, $set->remove($probe));
        }
    }

    /**
     * @return iterable<string, array{list<mixed>, int, mixed}>
     */
    public static function provideEqualKeysOfAnotherShape(): iterable
    {
        $types = TypeFactory::getInstance();
        $numbers = [0.5, BigDecimal::fromString('1.5'), BigInt::fromString('100000000000000000000')];
        $hashedMap = $types->persistentMapFromArray([Keyword::create('a'), 1]);
        $hashedMap->hash();

        yield 'a big int found by an equal big int' => [$numbers, 2, unserialize(serialize(BigInt::fromString('100000000000000000000')))];
        yield 'a decimal found by one of another scale' => [$numbers, 1, BigDecimal::fromString('1.50')];
        yield 'a float found by an equal ratio' => [$numbers, 0, Ratio::create(1, 2)];
        yield 'an int found by an equal big int' => [[1, 42, 100], 1, BigInt::fromInt(42)];
        yield 'a keyword found by a restored keyword' => [[Keyword::create('a'), Keyword::create('a', 'ns'), Keyword::create('b', 'ns')], 1, unserialize(serialize(Keyword::create('a', 'ns')))];
        yield 'a map found by an equal hashed map' => [[$types->persistentMapFromArray([Keyword::create('a'), 1])], 0, $hashedMap];
        yield 'a vector found by an equal list' => [[$types->persistentVectorFromArray([1]), $types->persistentVectorFromArray([1, 2])], 1, $types->persistentListFromArray([1, 2])];
    }

    /**
     * The issue's case: `(sorted-set 1)` and `(sorted-set 1.0)` are `=` but hash
     * differently. As keys they compare 0, and neither has an order against
     * `(sorted-set 2)`, so no hash decides which side of it they land on.
     */
    public function test_set_keys_compare_by_equality_not_by_hash(): void
    {
        $types = TypeFactory::getInstance();
        $one = $types->persistentSortedSetFromArray([1]);
        $oneFloat = $types->persistentSortedSetFromArray([1.0]);
        $two = $types->persistentSortedSetFromArray([2]);

        self::assertSame(0, SortedArrayHelper::defaultCompare($one, $oneFloat));
        self::assertSame(0, SortedArrayHelper::defaultCompare($oneFloat, $one));

        foreach ([[$one, $two], [$two, $one], [$oneFloat, $two], [$two, $oneFloat]] as [$a, $b]) {
            try {
                SortedArrayHelper::defaultCompare($a, $b);
                self::fail('expected unequal sets to throw');
            } catch (InvalidArgumentException $invalidArgumentException) {
                self::assertSame('Cannot compare :set with :set', $invalidArgumentException->getMessage());
            }
        }
    }

    public function test_a_sorted_set_finds_an_equal_hashed_map(): void
    {
        $types = TypeFactory::getInstance();
        $key = $types->persistentMapFromArray([Keyword::create('a'), 1]);
        $key->hash();

        $set = $types->persistentSortedSetFromArray([$key]);
        $fresh = $types->persistentMapFromArray([Keyword::create('a'), 1]);

        self::assertTrue($set->contains($fresh));
        self::assertCount(1, $set->add($fresh));
    }

    #[DataProvider('provideRefusedInserts')]
    public function test_inserting_a_key_of_another_kind_throws_and_keeps_the_set(mixed $stored, mixed $inserted, string $message): void
    {
        $set = TypeFactory::getInstance()->persistentSortedSetFromArray([$stored]);

        try {
            (void) $set->add($inserted);
            self::fail('expected the insert to throw');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertSame($message, $invalidArgumentException->getMessage());
        }

        self::assertCount(1, $set);
        self::assertTrue($set->contains($stored));
    }

    /**
     * @return iterable<string, array{mixed, mixed, string}>
     */
    public static function provideRefusedInserts(): iterable
    {
        $types = TypeFactory::getInstance();

        yield 'keyword and number' => [1, Keyword::create('a'), 'Cannot compare :number with :keyword'];
        yield 'bool and number' => [1, true, 'Cannot compare :number with :bool'];
        yield 'string and number' => [1, 'a', 'Cannot compare :number with :string'];
        yield 'keyword and symbol' => [Keyword::create('a'), Symbol::create('a'), 'Cannot compare :keyword with :symbol'];
        yield 'map and string' => [$types->persistentMapFromArray([1, 2]), '{1 3}', 'Cannot compare :map with :string'];
        yield 'two unequal maps' => [$types->persistentMapFromArray([1, 2]), $types->persistentMapFromArray([1, 3]), 'Cannot compare :map with :map'];
        yield 'two unequal sets' => [$types->persistentHashSetFromArray([1]), $types->persistentHashSetFromArray([2]), 'Cannot compare :set with :set'];
        yield 'a map and a set' => [$types->persistentMapFromArray([1, 2]), $types->persistentHashSetFromArray([1]), 'Cannot compare :map with :set'];
    }

    public function test_a_transient_is_never_comparable(): void
    {
        $transient = TypeFactory::getInstance()->persistentVectorFromArray([1])->asTransient();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('transient collections are not comparable');

        SortedArrayHelper::defaultCompare($transient, $transient);
    }

    public function test_a_lookup_with_a_key_of_another_kind_finds_nothing(): void
    {
        $types = TypeFactory::getInstance();
        $map = $types->persistentSortedMapFromArray([1, 'one', 2, 'two']);
        $set = $types->persistentSortedSetFromArray([1, 2]);

        foreach ([Keyword::create('a'), 'a', true, $types->persistentMapFromArray([1, 2])] as $key) {
            self::assertFalse($map->contains($key));
            self::assertNull($map->find($key));
            self::assertSame($map, $map->remove($key));
            self::assertFalse($set->contains($key));
            self::assertSame($set, $set->remove($key));

            $transient = $map->asTransient();
            self::assertFalse($transient->contains($key));
            self::assertNull($transient->find($key));
            self::assertCount(2, $transient->remove($key));
        }
    }

    public function test_a_sorted_set_is_unequal_to_a_set_of_another_kind(): void
    {
        $types = TypeFactory::getInstance();
        $sorted = $types->persistentSortedSetFromArray([1]);
        $hashed = $types->persistentHashSetFromArray([Keyword::create('a')]);

        self::assertFalse($sorted->equals($hashed));
        self::assertFalse($hashed->equals($sorted));
        self::assertFalse($types->persistentSortedMapFromArray([1, 2])->equals($types->persistentMapFromArray(['a', 2])));
    }

    public function test_a_user_comparator_still_throws_on_lookup(): void
    {
        $comparator = static function (mixed $a, mixed $b): int {
            if (!is_int($a) || !is_int($b)) {
                throw new InvalidArgumentException('only ints');
            }

            return $a <=> $b;
        };
        $set = TypeFactory::getInstance()->persistentSortedSetFromArray([1, 2], $comparator);

        $this->expectExceptionMessage('only ints');

        $set->contains('a');
    }

    /**
     * Every kind the comparator knows, with equal values of different shapes
     * (hashed, restored from `serialize`, other scale or type) next to each other.
     * `"2"`, `"10"` and `"1a"` made a cycle under PHP's `<=>` (#4148).
     *
     * @return list<mixed>
     */
    private function sample(): array
    {
        $types = TypeFactory::getInstance();
        $hashedMap = $types->persistentMapFromArray([Keyword::create('a'), 1]);
        $hashedMap->hash();

        $hashedSet = $types->persistentHashSetFromArray([1]);
        $hashedSet->hash();

        $atom = new Atom(null, 1);
        $fn = static fn(): int => 1;

        return [
            null, false, true,
            -9007199254740993, -9007199254740992, -1, 0, 1, 9007199254740992, 9007199254740993,
            -9007199254740992.0, -0.0, 1.0, 1.5, 9007199254740992.0, INF, -INF, NAN,
            BigInt::fromInt(1), BigInt::fromString('9007199254740993'), BigInt::fromString('100000000000000000000'),
            Ratio::create(1, 3), Ratio::create(3, 2),
            BigDecimal::fromString('0.33333333333333332'), BigDecimal::fromString('0.33333333333333333'),
            BigDecimal::fromString('1.0'), BigDecimal::fromString('1.00'),
            unserialize(serialize(BigInt::fromString('9007199254740993'))),
            unserialize(serialize(Ratio::create(1, 3))),
            '', 'a', 'ab', 'b', 'B', '1', '2', '9', '10', '1e1', '1a', ' 1', '1.0',
            Keyword::create('a'), Keyword::create('b'), Keyword::create('a', 'ns'), Keyword::create('b', 'ns'),
            Keyword::create('a', 'other'), unserialize(serialize(Keyword::create('a', 'ns'))),
            Keyword::create('10'), Keyword::create('1e1'), Keyword::create('a', '10'), Keyword::create('a', '1e1'),
            Symbol::create('a'), Symbol::create('b'), Symbol::create('ns/a'), Symbol::create('10'), Symbol::create('1e1'),
            UUID::fromString('00000000-0000-0000-0000-00000000000a'), UUID::fromString('00000000-0000-0000-0000-00000000000A'),
            UUID::fromString('00000000-0000-0000-0000-00000000000b'),
            $types->persistentMapFromArray([]), $types->persistentMapFromArray([Keyword::create('a'), 1]), $hashedMap,
            unserialize(serialize($hashedMap)), $types->persistentMapFromArray([Keyword::create('a'), 2]),
            $types->persistentMapFromArray([1, Keyword::create('a')]),
            $types->persistentMapFromArray([Keyword::create('a'), [1]]), $types->persistentMapFromArray([Keyword::create('a'), [2]]),
            $types->persistentHashSetFromArray([1]), $hashedSet, $types->persistentHashSetFromArray([2]),
            $types->persistentSortedSetFromArray([1]), $types->persistentSortedSetFromArray([2]),
            $types->persistentVectorFromArray([1]), $types->persistentVectorFromArray([1, 2]),
            $types->persistentListFromArray([1]), $types->persistentVectorFromArray([2]),
            unserialize(serialize($types->persistentVectorFromArray([1, 2]))),
            $atom, $atom, new Atom(null, 1), $fn, $fn, static fn(): int => 2,
            new PhelVar('user', 'x'), new PhelVar('user', 'x'), new Volatile(1), new Delay(static fn(): int => 1),
            new ExceptionInfo('m', null), RoundingMode::HalfEven, RoundingMode::HalfOdd,
            new DateTime('2020-01-01'), new DateTimeImmutable('2020-01-01'), new DateTime('2021-01-01'),
            new stdClass(), new stdClass(),
            [1, 2], [1, 2], ['1', 2], [1.0, 2], ['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1],
        ];
    }

    /**
     * The message `compare` gives for a pair, or null when the pair has an order.
     * The sample's sequential keys hold only numbers, so two of them always compare.
     * Values of no Phel kind compare only when `=`, except two dates (#4148).
     */
    private function refusal(mixed $a, mixed $b): ?string
    {
        $kindA = $this->kind($a);
        $kindB = $this->kind($b);

        if ($kindA === 'nil' || $kindB === 'nil' || $kindA === 'sequential' || $kindB === 'sequential') {
            return null;
        }

        if ($kindA !== $kindB) {
            return sprintf('Cannot compare :%s with :%s', $kindA, $kindB);
        }

        if (($kindA === 'map' || $kindA === 'set') && !new Equalizer()->equals($a, $b)) {
            return sprintf('Cannot compare :%s with :%s', $kindA, $kindB);
        }

        if ($kindA === 'other' && (!$a instanceof DateTimeInterface || !$b instanceof DateTimeInterface) && !new Equalizer()->equals($a, $b)) {
            return sprintf('Cannot compare :%s with :%s', PhelType::nameOf($a), PhelType::nameOf($b));
        }

        return null;
    }

    private function kind(mixed $value): string
    {
        return match (true) {
            $value === null => 'nil',
            is_bool($value) => 'bool',
            is_int($value), is_float($value), $value instanceof BigInt, $value instanceof Ratio, $value instanceof BigDecimal => 'number',
            is_string($value) => 'string',
            $value instanceof Keyword => 'keyword',
            $value instanceof Symbol => 'symbol',
            $value instanceof PersistentMapInterface => 'map',
            $value instanceof PersistentHashSetInterface => 'set',
            $value instanceof UUID => 'uuid',
            SequentialEquality::isSequential($value) => 'sequential',
            default => 'other',
        };
    }

    private function describe(mixed $value): string
    {
        if (is_float($value) || is_bool($value)) {
            return var_export($value, true);
        }

        return sprintf('%s(%s)', get_debug_type($value), (string) $value);
    }
}

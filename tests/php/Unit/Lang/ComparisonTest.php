<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang;

use DateTimeImmutable;
use InvalidArgumentException;
use Phel\Lang\Atom;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\Collections\SortedMap\SortedArrayHelper;
use Phel\Lang\Comparison;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\Symbol;
use Phel\Lang\TypeFactory;
use Phel\Lang\UUID;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

use function sprintf;

use const NAN;

/**
 * `Comparison` owns the order of `compare`. The natural order of sorted
 * collections is the same order with one difference: a vector, list or seq
 * sorts after a value of any other kind where `compare` throws.
 */
final class ComparisonTest extends TestCase
{
    public function test_both_orders_agree_unless_a_sequential_meets_another_kind(): void
    {
        $sample = self::sample();

        foreach ($sample as $a) {
            foreach ($sample as $b) {
                $strict = self::outcome(static fn(): int => Comparison::compare($a, $b));
                $sequentialLast = self::outcome(static fn(): int => Comparison::compareSequentialLast($a, $b));
                $label = sprintf('%s against %s', get_debug_type($a), get_debug_type($b));

                if ($a !== null && $b !== null && SequentialEquality::isSequential($a) !== SequentialEquality::isSequential($b)) {
                    self::assertIsString($strict, $label . ': compare refuses a sequential against another kind');
                    self::assertStringContainsString(':sequential', $strict, $label);
                    self::assertSame(SequentialEquality::isSequential($a) ? 1 : -1, $sequentialLast, $label);

                    continue;
                }

                self::assertSame($strict, $sequentialLast, $label);
                self::assertSame($sequentialLast, self::outcome(static fn(): int => SortedArrayHelper::defaultCompare($a, $b)), $label . ': the sorted fast paths');
            }
        }
    }

    /**
     * @return iterable<string, array{mixed, mixed, int|string}>
     */
    public static function provideSequentialPairs(): iterable
    {
        $vector = TypeFactory::getInstance()->persistentVectorFromArray(...);
        $list = TypeFactory::getInstance()->persistentListFromArray(...);

        yield 'element by element' => [$vector([1, 'a']), $vector([1, 'b']), -1];
        yield 'a shorter prefix first' => [$vector([1]), $vector([1, 2]), -1];
        yield 'a list against a vector' => [$list([1, 3]), $vector([1, 2]), 1];
        yield 'equal across types' => [$list([1, 2]), $vector([1, 2]), 0];
        yield 'nil element first' => [$vector([null]), $vector([0]), -1];
        yield 'nested' => [$vector([$vector([1, 2])]), $vector([$vector([1, 3])]), -1];
        yield 'elements of two kinds' => [$vector([1]), $vector(['a']), 'Cannot compare :number with :string'];
    }

    #[DataProvider('provideSequentialPairs')]
    public function test_sequential_values_compare_alike_in_both_orders(mixed $a, mixed $b, int|string $expected): void
    {
        self::assertSame($expected, self::outcome(static fn(): int => Comparison::compare($a, $b)));
        self::assertSame($expected, self::outcome(static fn(): int => Comparison::compareSequentialLast($a, $b)));
    }

    public function test_a_nested_sequential_against_another_kind_differs_at_depth(): void
    {
        $vector = TypeFactory::getInstance()->persistentVectorFromArray(...);
        $a = $vector([$vector([1]), 2]);
        $b = $vector([3, $vector([4])]);

        self::assertSame('Cannot compare :sequential with :number', self::outcome(static fn(): int => Comparison::compare($a, $b)));
        self::assertSame(1, Comparison::compareSequentialLast($a, $b));
        self::assertSame(-1, Comparison::compareSequentialLast($b, $a));
    }

    public function test_only_the_sorted_order_takes_the_same_instance_without_walking_it(): void
    {
        $vector = TypeFactory::getInstance()->persistentVectorFromArray([
            TypeFactory::getInstance()->persistentVectorFromArray([])->asTransient(),
        ]);

        self::assertSame(0, Comparison::compareSequentialLast($vector, $vector));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('transient collections are not comparable');
        Comparison::compare($vector, $vector);
    }

    /**
     * @return list<mixed>
     */
    private static function sample(): array
    {
        $types = TypeFactory::getInstance();

        return [
            null, false, true,
            -1, 0, 9007199254740993, 1.5, -0.0, NAN,
            BigInt::fromString('9007199254740993'), Ratio::create(1, 3), BigDecimal::fromString('0.5'),
            '', 'a', '10', '9',
            Keyword::create('a'), Keyword::createForNamespace('ns', 'a'),
            Symbol::create('a'), Symbol::createForNamespace('ns', 'a'),
            $types->persistentMapFromKVs('a', 1), $types->persistentMapFromKVs('a', 2),
            $types->persistentHashSetFromArray([1]),
            UUID::fromString('00000000-0000-0000-0000-00000000000a'),
            $types->persistentVectorFromArray([])->asTransient(),
            new Atom(null, 1), new stdClass(), [1, 2], ['1', 2],
            new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2021-01-01'),
            $types->persistentVectorFromArray([1, 2]), $types->persistentListFromArray([1, 3]), $types->persistentVectorFromArray([]),
        ];
    }

    /**
     * @param callable(): int $compare
     */
    private static function outcome(callable $compare): int|string
    {
        try {
            return $compare();
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $invalidArgumentException->getMessage();
        }
    }
}

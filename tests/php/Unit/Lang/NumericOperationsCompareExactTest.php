<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang;

use InvalidArgumentException;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\SortedMap\SortedArrayHelper;
use Phel\Lang\NumericOperations;
use Phel\Lang\Ratio;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function sprintf;
use function str_repeat;

use const INF;
use const NAN;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

final class NumericOperationsCompareExactTest extends TestCase
{
    /**
     * @param -1|0|1 $expected sign of compareExact($a, $b)
     */
    #[DataProvider('provideOrderedPairs')]
    public function test_it_compares_by_exact_value(mixed $a, mixed $b, int $expected): void
    {
        self::assertSame($expected, NumericOperations::compareExact($a, $b) <=> 0);
        self::assertSame(-$expected, NumericOperations::compareExact($b, $a) <=> 0);
    }

    /**
     * Sorted maps and sets take shortcuts for ints and floats; they must give
     * the same answer.
     *
     * @param -1|0|1 $expected
     */
    #[DataProvider('provideOrderedPairs')]
    public function test_the_natural_order_of_sorted_collections_agrees(mixed $a, mixed $b, int $expected): void
    {
        self::assertSame($expected, SortedArrayHelper::defaultCompare($a, $b) <=> 0);
        self::assertSame(-$expected, SortedArrayHelper::defaultCompare($b, $a) <=> 0);
    }

    /**
     * @return iterable<string, array{mixed, mixed, -1|0|1}>
     */
    public static function provideOrderedPairs(): iterable
    {
        yield 'ints' => [1, 2, -1];
        yield 'equal ints' => [7, 7, 0];
        yield 'int and equal BigInt' => [42, BigInt::fromInt(42), 0];
        yield 'int and equal float' => [1, 1.0, 0];
        yield 'int at 2^53 and the float at it' => [9007199254740992, 9007199254740992.0, 0];
        yield 'int above 2^53 and the float below it' => [9007199254740993, 9007199254740992.0, 1];
        yield 'int at -2^53 and the float at it' => [-9007199254740992, -9007199254740992.0, 0];
        yield 'int below -2^53 and the float above it' => [-9007199254740993, -9007199254740992.0, -1];
        yield 'float and int above 2^53' => [9007199254740992.0, 9007199254740993, -1];
        yield 'BigInt above 2^53 and the float below it' => [BigInt::fromString('9007199254740993'), 9007199254740992.0, 1];
        yield 'largest int and 2^63 as float' => [PHP_INT_MAX, 9.2233720368547758E18, -1];
        yield 'smallest int and -2^63 as float' => [PHP_INT_MIN, -9.2233720368547758E18, 0];
        yield 'float and equal ratio' => [0.5, Ratio::create(1, 2), 0];
        yield 'float 0.1 is above 1/10' => [0.1, Ratio::create(1, 10), 1];
        yield 'float 0.1 is above 0.1M' => [0.1, BigDecimal::fromString('0.1'), 1];
        yield '1/3 and a decimal below it' => [Ratio::create(1, 3), BigDecimal::fromString('0.33333333333333332'), 1];
        yield '1/3 and a closer decimal below it' => [Ratio::create(1, 3), BigDecimal::fromString('0.33333333333333333'), 1];
        yield '1/3 and a decimal above it' => [Ratio::create(1, 3), BigDecimal::fromString('0.33333333333333334'), -1];
        yield 'decimals of different scale' => [BigDecimal::fromString('1.0'), BigDecimal::fromString('1.00'), 0];
        yield 'decimal and int' => [BigDecimal::fromString('1.5'), 1, 1];
        yield 'decimal and equal ratio' => [BigDecimal::fromString('0.5'), Ratio::create(1, 2), 0];
        yield '1e300 and 10^300' => [1e300, BigInt::fromString('1' . str_repeat('0', 300)), 1];
        yield 'smallest subnormal and zero' => [5e-324, 0, 1];
        yield 'smallest subnormal and a tiny ratio' => [5e-324, Ratio::create(1, BigInt::fromString('1' . str_repeat('0', 400))), 1];
        yield 'negative zero and zero' => [-0.0, 0, 0];
        yield 'negative zero and positive zero' => [-0.0, 0.0, 0];
        yield 'negative float and negative ratio' => [-0.5, Ratio::create(-1, 3), -1];
        yield 'infinity and a large BigInt' => [INF, BigInt::fromString('1' . str_repeat('0', 400)), 1];
        yield 'negative infinity and a small BigInt' => [-INF, BigInt::fromString('-1' . str_repeat('0', 400)), -1];
        yield 'infinities' => [INF, INF, 0];
        yield 'NaN and NaN' => [NAN, NAN, 0];
        yield 'NaN and int' => [NAN, 1, 1];
        yield 'NaN and infinity' => [NAN, INF, 1];
        yield 'NaN and BigInt' => [NAN, BigInt::fromInt(1), 1];
        yield 'NaN and ratio' => [NAN, Ratio::create(1, 2), 1];
        yield 'NaN and decimal' => [NAN, BigDecimal::fromString('1.5'), 1];
    }

    public function test_the_order_is_transitive_over_every_kind_of_number(): void
    {
        $sample = [
            -INF, PHP_INT_MIN, -9.2233720368547758E18, -1, -0.5, Ratio::create(-1, 3), -0.0, 0, 0.0, 5e-324,
            0.1, Ratio::create(1, 10), BigDecimal::fromString('0.1'), Ratio::create(1, 3),
            BigDecimal::fromString('0.33333333333333332'), BigDecimal::fromString('0.33333333333333333'),
            0.5, Ratio::create(1, 2), BigDecimal::fromString('0.5'), 1, 1.0, BigInt::fromInt(1),
            BigDecimal::fromString('1.0'), BigDecimal::fromString('1.00'), 9007199254740992, 9007199254740992.0,
            9007199254740993, BigInt::fromString('9007199254740993'), PHP_INT_MAX, 9.2233720368547758E18,
            BigInt::fromString('9223372036854775808'), 1e300, BigInt::fromString('1' . str_repeat('0', 300)),
            INF, NAN,
        ];

        $cmp = [];
        foreach ($sample as $i => $a) {
            foreach ($sample as $j => $b) {
                $cmp[$i][$j] = NumericOperations::compareExact($a, $b) <=> 0;
            }
        }

        foreach ($cmp as $i => $row) {
            foreach ($row as $j => $c) {
                self::assertSame(-$c, $cmp[$j][$i], sprintf('antisymmetry of %d and %d', $i, $j));
                foreach ($cmp[$j] as $k => $d) {
                    if ($c <= 0 && $d <= 0) {
                        self::assertLessThanOrEqual(min($c, $d), $cmp[$i][$k], sprintf('transitivity of %d, %d, %d', $i, $j, $k));
                    }
                }
            }
        }
    }

    public function test_it_rejects_a_non_number(): void
    {
        $this->expectException(InvalidArgumentException::class);

        NumericOperations::compareExact(1, 'a');
    }
}

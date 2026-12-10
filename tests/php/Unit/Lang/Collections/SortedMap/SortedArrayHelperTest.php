<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\SortedMap;

use Closure;
use InvalidArgumentException;
use Phel\Lang\Collections\SortedMap\SortedArrayHelper;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SortedArrayHelperTest extends TestCase
{
    public function test_default_compare_integers(): void
    {
        self::assertSame(-1, SortedArrayHelper::defaultCompare(1, 2));
        self::assertSame(0, SortedArrayHelper::defaultCompare(2, 2));
        self::assertSame(1, SortedArrayHelper::defaultCompare(3, 2));
    }

    public function test_default_compare_strings(): void
    {
        self::assertSame(-1, SortedArrayHelper::defaultCompare('a', 'b'));
        self::assertSame(0, SortedArrayHelper::defaultCompare('b', 'b'));
        self::assertSame(1, SortedArrayHelper::defaultCompare('c', 'b'));
    }

    public function test_default_compare_keywords_by_name(): void
    {
        $a = Keyword::create('alpha');
        $b = Keyword::create('beta');
        $c = Keyword::create('gamma');

        self::assertLessThan(0, SortedArrayHelper::defaultCompare($a, $b));
        self::assertSame(0, SortedArrayHelper::defaultCompare($a, $a));
        self::assertGreaterThan(0, SortedArrayHelper::defaultCompare($c, $b));
    }

    public function test_default_compare_namespaced_keywords(): void
    {
        $a = Keyword::create('name', 'a');
        $b = Keyword::create('name', 'b');

        self::assertLessThan(0, SortedArrayHelper::defaultCompare($a, $b));
        self::assertGreaterThan(0, SortedArrayHelper::defaultCompare($b, $a));
    }

    public function test_default_compare_symbols_by_name(): void
    {
        $a = Symbol::create('alpha');
        $b = Symbol::create('beta');

        self::assertLessThan(0, SortedArrayHelper::defaultCompare($a, $b));
        self::assertGreaterThan(0, SortedArrayHelper::defaultCompare($b, $a));
    }

    public function test_default_compare_nan_equals_itself(): void
    {
        // PHP's `NAN <=> NAN` is 1; the default comparator instead treats NaN
        // as equal to itself (Java `Double.compare` / Clojure `compare`).
        self::assertSame(0, SortedArrayHelper::defaultCompare(NAN, NAN));
    }

    public function test_default_compare_nan_orders_after_every_number(): void
    {
        self::assertSame(1, SortedArrayHelper::defaultCompare(NAN, 1));
        self::assertSame(1, SortedArrayHelper::defaultCompare(NAN, PHP_INT_MAX));
        self::assertSame(-1, SortedArrayHelper::defaultCompare(1, NAN));
    }

    /**
     * @param list<mixed>  $sample
     * @param list<string> $expected row i holds the sign of compare(sample[i], sample[j]) for every j,
     *                               `x` where the pair has no order and throws
     */
    #[DataProvider('provideScalarOrderSamples')]
    public function test_default_compare_orders_scalars_and_names_of_one_kind(array $sample, array $expected): void
    {
        $actual = [];
        foreach ($sample as $a) {
            $row = '';
            foreach ($sample as $b) {
                try {
                    $c = SortedArrayHelper::defaultCompare($a, $b);
                    $row .= $c < 0 ? '<' : ($c > 0 ? '>' : '=');
                } catch (InvalidArgumentException) {
                    $row .= 'x';
                }
            }

            $actual[] = $row;
        }

        self::assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{list<mixed>, list<string>}>
     */
    public static function provideScalarOrderSamples(): iterable
    {
        yield 'scalars' => [
            [null, false, true, -1, 0, 1, 2, -0.0, 1.5, INF, -INF, NAN, '', '1', '10', 'a', 'b'],
            [
                '=<<<<<<<<<<<<<<<<',
                '>=<xxxxxxxxxxxxxx',
                '>>=xxxxxxxxxxxxxx',
                '>xx=<<<<<<><xxxxx',
                '>xx>=<<=<<><xxxxx',
                '>xx>>=<><<><xxxxx',
                '>xx>>>=>><><xxxxx',
                '>xx>=<<=<<><xxxxx',
                '>xx>>><>=<><xxxxx',
                '>xx>>>>>>=><xxxxx',
                '>xx<<<<<<<=<xxxxx',
                '>xx>>>>>>>>=xxxxx',
                '>xxxxxxxxxxx=<<<<',
                '>xxxxxxxxxxx>=<<<',
                '>xxxxxxxxxxx>>=<<',
                '>xxxxxxxxxxx>>>=<',
                '>xxxxxxxxxxx>>>>=',
            ],
        ];

        yield 'names' => [
            [
                null, false, true, '', 'a', 'b', ':a',
                Keyword::create('a'), Keyword::create('b'), Keyword::create('a', 'ns'),
                Symbol::create('a'), Symbol::create('b'), Symbol::create('ns/a'),
            ],
            [
                '=<<<<<<<<<<<<',
                '>=<xxxxxxxxxx',
                '>>=xxxxxxxxxx',
                '>xx=<<<xxxxxx',
                '>xx>=<>xxxxxx',
                '>xx>>=>xxxxxx',
                '>xx><<=xxxxxx',
                '>xxxxxx=<<xxx',
                '>xxxxxx>=<xxx',
                '>xxxxxx>>=xxx',
                '>xxxxxxxxx=<<',
                '>xxxxxxxxx>=<',
                '>xxxxxxxxx>>=',
            ],
        ];
    }

    public function test_resolve_null_returns_default_comparator(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);

        self::assertInstanceOf(Closure::class, $comp);
        self::assertSame(-1, $comp(1, 2));
    }

    public function test_resolve_null_returns_singleton(): void
    {
        $comp1 = SortedArrayHelper::resolveComparator(null);
        $comp2 = SortedArrayHelper::resolveComparator(null);

        self::assertSame($comp1, $comp2);
    }

    public function test_resolve_closure_returns_same_closure(): void
    {
        $custom = static fn(int $a, int $b): int => $b <=> $a;
        $result = SortedArrayHelper::resolveComparator($custom);

        self::assertSame($custom, $result);
    }

    public function test_resolve_callable_converts_to_closure(): void
    {
        $result = SortedArrayHelper::resolveComparator(strcmp(...));

        self::assertInstanceOf(Closure::class, $result);
    }

    public function test_search_empty_array(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);

        self::assertSame(-1, SortedArrayHelper::binarySearch([], 1, $comp));
    }

    public function test_search_finds_existing_key(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);
        $array = [1, 'a', 2, 'b', 3, 'c'];

        self::assertSame(0, SortedArrayHelper::binarySearch($array, 1, $comp));
        self::assertSame(2, SortedArrayHelper::binarySearch($array, 2, $comp));
        self::assertSame(4, SortedArrayHelper::binarySearch($array, 3, $comp));
    }

    public function test_search_returns_negative_for_missing_key(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);
        $array = [1, 'a', 3, 'c', 5, 'e'];

        // Missing key 2: insertion point is index 2 → returns -(2+1) = -3
        self::assertSame(-3, SortedArrayHelper::binarySearch($array, 2, $comp));
        // Missing key 4: insertion point is index 4 → returns -(4+1) = -5
        self::assertSame(-5, SortedArrayHelper::binarySearch($array, 4, $comp));
    }

    public function test_search_insertion_point_at_start(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);
        $array = [2, 'b', 3, 'c'];

        // Key 1 inserts at index 0 → returns -(0+1) = -1
        self::assertSame(-1, SortedArrayHelper::binarySearch($array, 1, $comp));
    }

    public function test_search_insertion_point_at_end(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);
        $array = [1, 'a', 2, 'b'];

        // Key 3 inserts at index 4 → returns -(4+1) = -5
        self::assertSame(-5, SortedArrayHelper::binarySearch($array, 3, $comp));
    }

    public function test_search_with_custom_comparator(): void
    {
        $reverse = static fn(int $a, int $b): int => $b <=> $a;
        $array = [3, 'c', 2, 'b', 1, 'a']; // reverse sorted

        self::assertSame(0, SortedArrayHelper::binarySearch($array, 3, $reverse));
        self::assertSame(2, SortedArrayHelper::binarySearch($array, 2, $reverse));
        self::assertSame(4, SortedArrayHelper::binarySearch($array, 1, $reverse));
    }

    public function test_search_single_element(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);
        $array = [5, 'e'];

        self::assertSame(0, SortedArrayHelper::binarySearch($array, 5, $comp));
        self::assertSame(-1, SortedArrayHelper::binarySearch($array, 3, $comp));
        self::assertSame(-3, SortedArrayHelper::binarySearch($array, 7, $comp));
    }

    public function test_search_with_keywords(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);
        $a = Keyword::create('a');
        $b = Keyword::create('b');
        $c = Keyword::create('c');
        $array = [$a, 1, $b, 2, $c, 3];

        self::assertSame(0, SortedArrayHelper::binarySearch($array, $a, $comp));
        self::assertSame(2, SortedArrayHelper::binarySearch($array, $b, $comp));
        self::assertSame(4, SortedArrayHelper::binarySearch($array, $c, $comp));
    }

    public function test_search_finds_nan_key_with_default_comparator(): void
    {
        $comp = SortedArrayHelper::resolveComparator(null);
        // NaN sorts after every number, so it lives at the end of the array.
        $array = [1, 'a', 2, 'b', NAN, 'n'];

        self::assertSame(4, SortedArrayHelper::binarySearch($array, NAN, $comp));
    }
}

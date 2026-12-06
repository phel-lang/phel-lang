<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Generators;

use ArrayIterator;
use ArrayObject;
use Generator;
use Phel\Lang\Generators\CombineGenerator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CombineGeneratorTest extends TestCase
{
    public function test_concat_skips_null_arguments(): void
    {
        $result = CombineGenerator::concat([1, 2], null, [3, 4]);

        self::assertSame([1, 2, 3, 4], iterator_to_array($result, false));
    }

    public function test_concat_preserves_null_values_in_collections(): void
    {
        $result = CombineGenerator::concat([1, null, 2], [3]);

        self::assertSame([1, null, 2, 3], iterator_to_array($result, false));
    }

    public function test_interpose_basic(): void
    {
        $result = CombineGenerator::interpose(',', [1, 2, 3]);

        self::assertSame([1, ',', 2, ',', 3], iterator_to_array($result, false));
    }

    public function test_interpose_single_element(): void
    {
        $result = CombineGenerator::interpose(',', [1]);

        self::assertSame([1], iterator_to_array($result, false));
    }

    public function test_interpose_empty(): void
    {
        $result = CombineGenerator::interpose(',', []);

        self::assertSame([], iterator_to_array($result, false));
    }

    public function test_interpose_with_string(): void
    {
        $result = CombineGenerator::interpose('-', 'abc');

        self::assertSame(['a', '-', 'b', '-', 'c'], iterator_to_array($result, false));
    }

    public function test_interleave_basic(): void
    {
        $result = CombineGenerator::interleave([1, 2, 3], ['a', 'b', 'c']);

        self::assertSame([1, 'a', 2, 'b', 3, 'c'], iterator_to_array($result, false));
    }

    public function test_interleave_different_lengths(): void
    {
        $result = CombineGenerator::interleave([1, 2, 3], ['a', 'b']);

        self::assertSame([1, 'a', 2, 'b'], iterator_to_array($result, false));
    }

    public function test_interleave_stops_on_nil_input(): void
    {
        $result = CombineGenerator::interleave([1, 2, 3], null);

        self::assertSame([], iterator_to_array($result, false));
    }

    public function test_interleave_empty(): void
    {
        $result = CombineGenerator::interleave();

        self::assertSame([], iterator_to_array($result, false));
    }

    public function test_interleave_three_iterables(): void
    {
        $result = CombineGenerator::interleave([1, 2], ['a', 'b'], ['x', 'y']);

        self::assertSame([1, 'a', 'x', 2, 'b', 'y'], iterator_to_array($result, false));
    }

    public function test_map_multi_basic(): void
    {
        $result = CombineGenerator::mapMulti(
            static fn($a, $b): int => $a + $b,
            [1, 2, 3],
            [10, 20, 30],
        );

        self::assertSame([11, 22, 33], iterator_to_array($result, false));
    }

    public function test_map_multi_stops_at_shortest(): void
    {
        $result = CombineGenerator::mapMulti(
            static fn($a, $b): int => $a + $b,
            [1, 2, 3, 4, 5],
            [10, 20],
        );

        self::assertSame([11, 22], iterator_to_array($result, false));
    }

    public function test_map_multi_empty_iterables(): void
    {
        $result = CombineGenerator::mapMulti(
            static fn($a, $b): int => $a + $b,
        );

        self::assertSame([], iterator_to_array($result, false));
    }

    public function test_map_multi_three_iterables(): void
    {
        $result = CombineGenerator::mapMulti(
            static fn($a, $b, $c): int => $a + $b + $c,
            [1, 2],
            [10, 20],
            [100, 200],
        );

        self::assertSame([111, 222], iterator_to_array($result, false));
    }

    public function test_map_multi_reads_no_element_ahead_of_two_sources(): void
    {
        $pulls = new ArrayObject([0, 0]);
        $result = CombineGenerator::mapMulti(
            static fn($a, $b): int => $a + $b,
            $this->counted($pulls, 0, [1, 2, 3, 4]),
            $this->counted($pulls, 1, [10, 20, 30, 40]),
        );

        self::assertSame([11, 22], $this->takeValues($result, 2));
        self::assertSame([2, 2], $pulls->getArrayCopy());
    }

    public function test_map_multi_reads_no_element_ahead_of_three_sources(): void
    {
        $pulls = new ArrayObject([0, 0, 0]);
        $result = CombineGenerator::mapMulti(
            static fn($a, $b, $c): int => $a + $b + $c,
            $this->counted($pulls, 0, [1, 2, 3]),
            $this->counted($pulls, 1, [10, 20, 30]),
            $this->counted($pulls, 2, [100, 200, 300]),
        );

        self::assertSame([111, 222], $this->takeValues($result, 2));
        self::assertSame([2, 2, 2], $pulls->getArrayCopy());
    }

    public function test_map_multi_touches_nothing_before_the_first_read(): void
    {
        $pulls = new ArrayObject([0, 0]);
        $result = CombineGenerator::mapMulti(
            static fn($a, $b): int => $a + $b,
            $this->counted($pulls, 0, [1]),
            $this->counted($pulls, 1, [10]),
        );

        self::assertSame([0, 0], $pulls->getArrayCopy());
        self::assertSame([11], $this->takeValues($result, 1));
        self::assertSame([1, 1], $pulls->getArrayCopy());
    }

    public function test_map_multi_stops_at_the_first_exhausted_source_without_calling_f(): void
    {
        $pulls = new ArrayObject([0, 0, 0]);
        $calls = new ArrayObject([0]);
        $result = CombineGenerator::mapMulti(
            static function ($a, $b, $c) use ($calls): int {
                ++$calls[0];

                return $a + $b + $c;
            },
            $this->counted($pulls, 0, [1, 2, 3]),
            $this->counted($pulls, 1, [10]),
            $this->counted($pulls, 2, [100, 200, 300]),
        );

        self::assertSame([111], iterator_to_array($result, false));
        self::assertSame(1, $calls[0]);
        self::assertSame([2, 1, 1], $pulls->getArrayCopy(), 'the source after the exhausted one is not advanced');
    }

    public function test_map_multi_does_not_touch_an_element_past_the_last_read(): void
    {
        $failing = (static function (): Generator {
            yield 1;
            yield 2;

            throw new RuntimeException('element 3 was read');
        })();
        $result = CombineGenerator::mapMulti(
            static fn($a, $b): int => $a + $b,
            $failing,
            [10, 20, 30],
        );

        self::assertSame([11, 22], $this->takeValues($result, 2));
    }

    public function test_map_multi_reads_one_iterator_in_two_positions_as_one_source(): void
    {
        $iterator = new ArrayIterator([1, 2, 3]);
        $result = CombineGenerator::mapMulti(static fn($a, $b): array => [$a, $b], $iterator, $iterator);

        self::assertSame([[1, 1], [2, 2], [3, 3]], iterator_to_array($result, false));
    }

    public function test_map_multi_reads_one_iterator_in_three_positions_as_one_source(): void
    {
        $iterator = new ArrayIterator([1, 2, 3]);
        $result = CombineGenerator::mapMulti(
            static fn($a, $b, $c): array => [$a, $b, $c],
            $iterator,
            [10, 20],
            $iterator,
        );

        self::assertSame([[1, 10, 1], [2, 20, 2]], iterator_to_array($result, false));
    }

    public function test_interleave_reads_one_iterator_in_two_positions_as_one_source(): void
    {
        $iterator = new ArrayIterator([1, 2, 3]);
        $result = CombineGenerator::interleave($iterator, $iterator);

        self::assertSame([1, 1, 2, 2, 3, 3], iterator_to_array($result, false));
    }

    public function test_interleave_reads_no_element_ahead(): void
    {
        $pulls = new ArrayObject([0, 0]);
        $result = CombineGenerator::interleave(
            $this->counted($pulls, 0, [1, 2, 3]),
            $this->counted($pulls, 1, ['a', 'b', 'c']),
        );

        self::assertSame([1, 'a'], $this->takeValues($result, 2));
        self::assertSame([1, 1], $pulls->getArrayCopy());
        $result->next();
        self::assertSame(2, $result->current());
        self::assertSame([2, 2], $pulls->getArrayCopy());
    }

    public function test_concat_touches_each_source_only_when_the_previous_one_ends(): void
    {
        $pulls = new ArrayObject([0, 0]);
        $result = CombineGenerator::concat(
            $this->counted($pulls, 0, [1, 2]),
            $this->counted($pulls, 1, [3, 4]),
        );

        self::assertSame([0, 0], $pulls->getArrayCopy());
        self::assertSame([1, 2], $this->takeValues($result, 2));
        self::assertSame([2, 0], $pulls->getArrayCopy());
        $result->next();
        self::assertSame(3, $result->current());
        self::assertSame([2, 1], $pulls->getArrayCopy());
    }

    /**
     * @param ArrayObject<int, int> $pulls
     * @param list<mixed>           $values
     *
     * @return Generator<int, mixed>
     */
    private function counted(ArrayObject $pulls, int $source, array $values): Generator
    {
        foreach ($values as $value) {
            ++$pulls[$source];
            yield $value;
        }
    }

    /**
     * Reads the first `$n` values the way a lazy seq does: `next()` only
     * before reading the following value.
     *
     * @param Generator<mixed, mixed> $generator
     *
     * @return list<mixed>
     */
    private function takeValues(Generator $generator, int $n): array
    {
        $values = [];
        for ($i = 0; $i < $n; ++$i) {
            if ($i > 0) {
                $generator->next();
            }

            $values[] = $generator->current();
        }

        return $values;
    }
}

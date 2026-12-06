<?php

declare(strict_types=1);

namespace Phel\Lang\Generators;

use Generator;
use Iterator;

use function count;

/**
 * Multi-source and separator-aware combining generators.
 *
 * Each operation orchestrates one or more input sequences to produce a combined
 * output — concatenation, round-robin interleaving, element-wise zipping, and
 * separator insertion. Shared sequence helpers normalize arbitrary iterables
 * into Iterator instances so advancement can be controlled step by step.
 */
final class CombineGenerator
{
    /**
     * Concatenates multiple iterables into a single lazy sequence.
     * Yields all elements from the first iterable, then all from the second, etc.
     *
     * IMPORTANT: Null arguments are skipped (they contribute nothing to concatenation).
     * This matches Clojure semantics where (concat [1 2] nil [3]) => (1 2 3).
     * However, null VALUES inside collections are preserved.
     *
     * Examples:
     *   concat([1, 2], [3, 4])        // => [1, 2, 3, 4]
     *   concat([1, 2], null, [3, 4])  // => [1, 2, 3, 4]  - null arg skipped
     *   concat([1, null, 2], [3])     // => [1, null, 2, 3] - null value kept
     *
     * @return Generator<int, mixed>
     */
    public static function concat(mixed ...$iterables): Generator
    {
        foreach ($iterables as $iterable) {
            // Skip null arguments - cannot concatenate null
            if ($iterable === null) {
                continue;
            }

            foreach (SequenceGenerator::elementsOf($iterable) as $value) {
                yield $value;
            }
        }
    }

    /**
     * Interleaves multiple iterables.
     * Returns elements by taking one from each iterable in turn.
     * Stops as soon as any iterable is exhausted, without a partial round.
     *
     * Examples:
     *   interleave([1, 2, 3], ['a', 'b', 'c'])  // => [1, 'a', 2, 'b', 3, 'c']
     *   interleave([1, 2], ['a', 'b'], ['x', 'y'])  // => [1, 'a', 'x', 2, 'b', 'y']
     *   interleave([1, 2, 3], ['a', 'b'])  // => [1, 'a', 2, 'b']
     *
     * @param mixed ...$iterables The sequences to interleave
     *
     * @return Generator<int, mixed>
     */
    public static function interleave(mixed ...$iterables): Generator
    {
        if ($iterables === []) {
            return;
        }

        foreach ($iterables as $iterable) {
            if ($iterable === null) {
                return;
            }
        }

        $iterators = array_map(SequenceGenerator::toIterator(...), $iterables);

        if (!self::allIteratorsValid($iterators)) {
            return;
        }

        $sources = self::distinct($iterators);

        do {
            foreach ($iterators as $iterator) {
                yield $iterator->current();
            }
        } while (self::advanceAll($sources));
    }

    /**
     * Returns elements from an iterable with a separator between them.
     * The separator is not added before the first element or after the last element.
     *
     * Examples:
     *   interpose(',', [1, 2, 3])  // => [1, ',', 2, ',', 3]
     *   interpose('-', 'abc')      // => ['a', '-', 'b', '-', 'c']
     *   interpose(',', [1])        // => [1]
     *
     * @return Generator<int, mixed>
     */
    public static function interpose(mixed $separator, mixed $iterable): Generator
    {
        $first = true;
        foreach (SequenceGenerator::elementsOf($iterable) as $value) {
            if (!$first) {
                yield $separator;
            }

            yield $value;
            $first = false;
        }
    }

    /**
     * Maps a function over multiple iterables.
     * Applies the function to corresponding elements from each iterable.
     * Stops when the shortest iterable is exhausted.
     *
     * Examples:
     *   mapMulti(fn($a, $b) => $a + $b, [1, 2, 3], [10, 20, 30])  // => [11, 22, 33]
     *   mapMulti(fn($a, $b) => $a . $b, ['a', 'b'], ['1', '2'])   // => ['a1', 'b2']
     *   mapMulti(fn($a, $b) => $a + $b, [1, 2, 3], [10, 20])      // => [11, 22] (stops at shortest)
     *
     * @param callable(mixed...): mixed $f            The mapping function, one argument per iterable
     * @param mixed                     ...$iterables The sequences to map over
     *
     * @return Generator<int, mixed>
     */
    public static function mapMulti(callable $f, mixed ...$iterables): Generator
    {
        if ($iterables === []) {
            return;
        }

        $iterators = array_map(SequenceGenerator::toIterator(...), $iterables);

        if (!self::allIteratorsValid($iterators)) {
            return;
        }

        $sources = self::distinct($iterators);

        do {
            $values = [];
            foreach ($iterators as $iterator) {
                $values[] = $iterator->current();
            }

            yield $f(...$values);
        } while (self::advanceAll($sources));
    }

    /**
     * Checks if all iterators in the array are still valid.
     *
     * @param Iterator<mixed, mixed>[] $iterators
     */
    private static function allIteratorsValid(array $iterators): bool
    {
        return array_all($iterators, static fn(Iterator $iterator): bool => $iterator->valid());
    }

    /**
     * Each iterator once, in order of first appearance. A PHP iterator passed
     * in two positions is one object: advancing it once per position would
     * skip elements.
     *
     * @param array<Iterator<mixed, mixed>> $iterators
     *
     * @return array<Iterator<mixed, mixed>>
     */
    private static function distinct(array $iterators): array
    {
        $distinct = [];
        foreach ($iterators as $iterator) {
            $distinct[spl_object_id($iterator)] ??= $iterator;
        }

        return count($distinct) === count($iterators) ? $iterators : array_values($distinct);
    }

    /**
     * Moves every iterator to its next element, in order, and stops at the
     * first one that ends. Called at the start of a round rather than after a
     * read: advancing a lazy seq realizes its next element.
     *
     * @param Iterator<mixed, mixed>[] $iterators
     */
    private static function advanceAll(array $iterators): bool
    {
        foreach ($iterators as $iterator) {
            $iterator->next();
            if (!$iterator->valid()) {
                return false;
            }
        }

        return true;
    }
}

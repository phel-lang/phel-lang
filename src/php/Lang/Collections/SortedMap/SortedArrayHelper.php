<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\SortedMap;

use Closure;
use InvalidArgumentException;
use Phel\Lang\Comparison;
use Phel\Lang\Keyword;
use Phel\Lang\NumericOperations;

use function count;
use function is_float;
use function is_int;
use function is_nan;
use function is_string;
use function strcmp;

/**
 * Shared binary search and comparator logic for sorted collections.
 */
final class SortedArrayHelper
{
    /** Every int up to 2^53 is a float, so PHP's int-float `<=>` is exact there. */
    private const int EXACT_FLOAT_INT = 9007199254740992;

    /** @var (Closure(mixed, mixed): int)|null */
    private static ?Closure $defaultComparator = null;

    /**
     * Default comparator: the order of `compare`, owned by {@see Comparison},
     * except that a sequential key sorts after any other kind (#4111). A pair
     * without an order throws `InvalidArgumentException` instead of merging
     * the two keys. Only the fast paths for the common key types live here.
     */
    public static function defaultCompare(mixed $a, mixed $b): int
    {
        if (is_int($a)) {
            if (is_int($b)) {
                return $a <=> $b;
            }

            if (is_float($b)) {
                return $a <= self::EXACT_FLOAT_INT && $a >= -self::EXACT_FLOAT_INT && !is_nan($b)
                    ? $a <=> $b
                    : NumericOperations::compareExact($a, $b);
            }
        } elseif (is_string($a)) {
            if (is_string($b)) {
                return strcmp($a, $b) <=> 0;
            }
        } elseif (is_float($a)) {
            if (is_float($b) && !is_nan($a) && !is_nan($b)) {
                return $a <=> $b;
            }

            if (is_int($b) && $b <= self::EXACT_FLOAT_INT && $b >= -self::EXACT_FLOAT_INT && !is_nan($a)) {
                return $a <=> $b;
            }

            if (is_float($b) || is_int($b)) {
                return NumericOperations::compareExact($a, $b);
            }
        } elseif ($a instanceof Keyword && $b instanceof Keyword) {
            return $a->compareTo($b);
        }

        return Comparison::compareSequentialLast($a, $b);
    }

    /**
     * Resolves a user-provided comparator into a non-null Closure.
     * Returns the default comparator when null is given.
     *
     * A user comparator may be spaceship-style (`int`) or predicate-style
     * (`bool`, e.g. Phel's `<`); {@see self::adaptForBinarySearch()} is what
     * collapses both shapes down to `int`.
     *
     * The parameter stays an unparameterised `?callable`: Psalm cannot relate a
     * signatured callable type to the `instanceof Closure` narrowing below.
     *
     * @return Closure(mixed, mixed): (bool|int)
     */
    public static function resolveComparator(?callable $comparator): Closure
    {
        if ($comparator === null) {
            return self::$defaultComparator ??= self::defaultCompare(...);
        }

        return $comparator instanceof Closure ? $comparator : Closure::fromCallable($comparator);
    }

    /**
     * Wraps a comparator so the binary search receives an int regardless
     * of whether the user passed a spaceship-style comparator (returning
     * negative/zero/positive) or a predicate-style comparator returning
     * a boolean (such as `<` or `>`).
     *
     * @param Closure(mixed, mixed): (bool|int) $comparator
     *
     * @return Closure(mixed, mixed): int
     */
    public static function adaptForBinarySearch(Closure $comparator): Closure
    {
        if ($comparator === self::$defaultComparator) {
            return $comparator;
        }

        return static function (mixed $a, mixed $b) use ($comparator): int {
            $result = $comparator($a, $b);
            if (is_int($result)) {
                return $result;
            }

            if ($result) {
                return -1;
            }

            return $comparator($b, $a) ? 1 : 0;
        };
    }

    /**
     * Binary search for a key in a sorted flat [k, v, k, v, ...] array.
     *
     * @param array<int, mixed>          $array      The flat sorted array
     * @param mixed                      $key        The key to search for
     * @param Closure(mixed, mixed): int $comparator Non-null comparator function,
     *                                               already normalised by
     *                                               {@see self::adaptForBinarySearch()}
     *
     * @return int The array index (even) if found, or -(insertionPoint) - 1 if not found
     */
    public static function binarySearch(array $array, mixed $key, Closure $comparator): int
    {
        $low = 0;
        $high = (int) (count($array) / 2) - 1;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $cmp = $comparator($array[$mid * 2], $key);

            if ($cmp < 0) {
                $low = $mid + 1;
            } elseif ($cmp > 0) {
                $high = $mid - 1;
            } else {
                return $mid * 2;
            }
        }

        return -(($low * 2) + 1);
    }

    /**
     * {@see self::binarySearch()} for a read. Under the natural order a key
     * that cannot be compared with the stored keys is absent, as inserting it
     * would have thrown, so `get`, `contains?`, `dissoc` and `=` answer instead
     * of throwing. A user comparator's errors still reach the caller.
     *
     * @internal for the sorted map and its transient, outside the public API
     *
     * @param array<int, mixed>          $array
     * @param Closure(mixed, mixed): int $comparator
     */
    public static function lookup(array $array, mixed $key, Closure $comparator, bool $naturalOrder): int
    {
        try {
            return self::binarySearch($array, $key, $comparator);
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $naturalOrder ? -1 : throw $invalidArgumentException;
        }
    }
}

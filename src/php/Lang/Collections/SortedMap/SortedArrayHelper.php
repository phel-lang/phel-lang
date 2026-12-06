<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\SortedMap;

use Closure;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\IteratorUnwrapper;
use Phel\Lang\NamedInterface;
use Traversable;

use function count;
use function is_float;
use function is_int;
use function is_nan;
use function is_object;

/**
 * Shared binary search and comparator logic for sorted collections.
 */
final class SortedArrayHelper
{
    /** @var (Closure(mixed, mixed): int)|null */
    private static ?Closure $defaultComparator = null;

    /**
     * Default comparator: two sequential collections by their elements, a
     * sequential collection after any other value, keywords and symbols by
     * full name, everything else via spaceship operator.
     */
    public static function defaultCompare(mixed $a, mixed $b): int
    {
        if (is_object($a)) {
            if ($a instanceof NamedInterface && $b instanceof NamedInterface) {
                return $a->getFullName() <=> $b->getFullName();
            }

            $order = self::sequentialOrder($a, $b);
            if ($order !== null) {
                return $order;
            }
        } elseif (is_object($b)) {
            $order = self::sequentialOrder($a, $b);
            if ($order !== null) {
                return $order;
            }
        }

        // PHP's `NAN <=> x` is 1 for every operand (even NaN itself), which is
        // not a total order, so the binary search can never relocate an
        // existing NaN and sorted collections end up storing duplicates. Match
        // Java `Double.compare` / Clojure `compare`: NaN equals itself and
        // orders after every other value, restoring a total order.
        $aIsNan = is_float($a) && is_nan($a);
        $bIsNan = is_float($b) && is_nan($b);
        if ($aIsNan || $bIsNan) {
            return $aIsNan <=> $bIsNan;
        }

        return $a <=> $b;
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
     * Element by element, a shorter prefix first. A loop over the elements and
     * recursion only into nested collections, so a long list cannot overflow
     * the stack.
     *
     * @param Traversable<mixed> $a
     * @param Traversable<mixed> $b
     */
    private static function compareSequential(Traversable $a, Traversable $b): int
    {
        $left = IteratorUnwrapper::unwrap($a);
        $right = IteratorUnwrapper::unwrap($b);
        $left->rewind();
        $right->rewind();

        while (true) {
            $leftValid = $left->valid();
            $rightValid = $right->valid();
            if (!$leftValid || !$rightValid) {
                return $leftValid <=> $rightValid;
            }

            $cmp = self::defaultCompare($left->current(), $right->current());
            if ($cmp !== 0) {
                return $cmp;
            }

            $left->next();
            $right->next();
        }
    }

    /**
     * On two objects `<=>` compares private fields such as a hash cache, and
     * against a scalar it casts or prints the object, so a list or vector would
     * order by its internal state. Null when neither side is sequential.
     */
    private static function sequentialOrder(mixed $a, mixed $b): ?int
    {
        $aIsSequential = SequentialEquality::isSequential($a);
        $bIsSequential = SequentialEquality::isSequential($b);
        if ($aIsSequential && $bIsSequential) {
            return $a === $b ? 0 : self::compareSequential($a, $b);
        }

        if ($aIsSequential || $bIsSequential) {
            return $aIsSequential ? 1 : -1;
        }

        return null;
    }
}

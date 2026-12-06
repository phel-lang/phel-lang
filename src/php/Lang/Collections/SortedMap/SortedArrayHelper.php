<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\SortedMap;

use ArithmeticError;
use Closure;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\Collections\Struct\AbstractPersistentStruct;
use Phel\Lang\Hasher;
use Phel\Lang\IteratorUnwrapper;
use Phel\Lang\NamedInterface;
use Phel\Lang\NumericCoercion;
use Phel\Lang\NumericOperations;
use Phel\Lang\Ratio;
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

    private static ?Hasher $hasher = null;

    /**
     * Default comparator. Scalars compare with `<=>`, keywords and symbols by
     * full name. When either side is another object, see
     * {@see self::compareWithObject()}.
     */
    public static function defaultCompare(mixed $a, mixed $b): int
    {
        if (is_object($a)) {
            if ($a instanceof NamedInterface && $b instanceof NamedInterface) {
                return $a->getFullName() <=> $b->getFullName();
            }

            return self::compareWithObject($a, $b);
        }

        if (is_object($b)) {
            return self::compareWithObject($a, $b);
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
     * On an object `<=>` reads private fields such as a hash cache, or casts
     * the object to a number against a scalar, so it is the last resort here:
     * numbers compare by value, maps and sets after numbers and names, and a
     * sequential collection by its elements and after every other value.
     */
    private static function compareWithObject(mixed $a, mixed $b): int
    {
        $aIsNan = is_float($a) && is_nan($a);
        $bIsNan = is_float($b) && is_nan($b);
        if ($aIsNan || $bIsNan) {
            return $aIsNan <=> $bIsNan;
        }

        if ($a === $b) {
            return 0;
        }

        $aIsNumber = self::isNumber($a);
        $bIsNumber = self::isNumber($b);
        if ($aIsNumber && $bIsNumber) {
            return self::compareNumbers($a, $b);
        }

        $aIsUnordered = self::isUnorderedCollection($a);
        $bIsUnordered = self::isUnorderedCollection($b);
        if ($aIsUnordered && $bIsUnordered) {
            return self::compareUnordered($a, $b);
        }

        if ($aIsUnordered && ($bIsNumber || $b instanceof NamedInterface)) {
            return 1;
        }

        if ($bIsUnordered && ($aIsNumber || $a instanceof NamedInterface)) {
            return -1;
        }

        $aIsSequential = SequentialEquality::isSequential($a);
        $bIsSequential = SequentialEquality::isSequential($b);
        if ($aIsSequential && $bIsSequential) {
            return self::compareSequential($a, $b);
        }

        if ($aIsSequential || $bIsSequential) {
            return $aIsSequential ? 1 : -1;
        }

        return $a <=> $b;
    }

    private static function compareNumbers(mixed $a, mixed $b): int
    {
        try {
            return NumericOperations::compare($a, $b) <=> 0;
        } catch (ArithmeticError) {
            // A ratio such as 1/3 has no exact decimal form to meet a BigDecimal.
            return NumericCoercion::toFloat($a) <=> NumericCoercion::toFloat($b);
        }
    }

    /**
     * Equal values compare 0, unequal ones by value hash, then by kind and by
     * the sorted hashes of their entries, which tells apart maps whose hashes
     * cancel out, such as `{:a 1}` and `{1 :a}`. Only values that agree on all
     * of these fall back to `<=>`.
     *
     * @param PersistentHashSetInterface<mixed>|PersistentMapInterface<mixed, mixed> $a
     * @param PersistentHashSetInterface<mixed>|PersistentMapInterface<mixed, mixed> $b
     */
    private static function compareUnordered(PersistentMapInterface|PersistentHashSetInterface $a, PersistentMapInterface|PersistentHashSetInterface $b): int
    {
        if ($a->equals($b) && $b->equals($a)) {
            return 0;
        }

        $byHash = $a->hash() <=> $b->hash();
        if ($byHash !== 0) {
            return $byHash;
        }

        $byKind = self::unorderedKind($a) <=> self::unorderedKind($b);
        if ($byKind !== 0) {
            return $byKind;
        }

        $byEntries = self::entryHashes($a) <=> self::entryHashes($b);
        if ($byEntries !== 0) {
            return $byEntries;
        }

        return $a <=> $b;
    }

    /**
     * @param PersistentHashSetInterface<mixed>|PersistentMapInterface<mixed, mixed> $value
     */
    private static function unorderedKind(PersistentMapInterface|PersistentHashSetInterface $value): string
    {
        if ($value instanceof AbstractPersistentStruct) {
            return $value::class;
        }

        return $value instanceof PersistentMapInterface ? 'map' : 'set';
    }

    /**
     * @param PersistentHashSetInterface<mixed>|PersistentMapInterface<mixed, mixed> $value
     *
     * @return list<array{int, int}>
     */
    private static function entryHashes(PersistentMapInterface|PersistentHashSetInterface $value): array
    {
        $hasher = self::$hasher ??= new Hasher();
        $hashes = [];
        if ($value instanceof PersistentMapInterface) {
            foreach ($value as $key => $entry) {
                $hashes[] = [$hasher->hash($key), $hasher->hash($entry)];
            }
        } else {
            foreach ($value as $element) {
                $hashes[] = [$hasher->hash($element), 0];
            }
        }

        sort($hashes);

        return $hashes;
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value)
            || is_float($value)
            || $value instanceof BigInt
            || $value instanceof Ratio
            || $value instanceof BigDecimal;
    }

    /**
     * @phpstan-assert-if-true PersistentMapInterface<mixed, mixed>|PersistentHashSetInterface<mixed> $value
     *
     * @psalm-assert-if-true PersistentMapInterface<mixed, mixed>|PersistentHashSetInterface<mixed> $value
     */
    private static function isUnorderedCollection(mixed $value): bool
    {
        return $value instanceof PersistentMapInterface || $value instanceof PersistentHashSetInterface;
    }
}

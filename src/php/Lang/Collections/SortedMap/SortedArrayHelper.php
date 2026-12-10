<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\SortedMap;

use Closure;
use DateTimeInterface;
use InvalidArgumentException;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\HashSet\TransientHashSetInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Map\TransientMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\Collections\Vector\TransientVectorInterface;
use Phel\Lang\Equalizer;
use Phel\Lang\IteratorUnwrapper;
use Phel\Lang\Keyword;
use Phel\Lang\NumericOperations;
use Phel\Lang\PhelType;
use Phel\Lang\Ratio;
use Phel\Lang\Symbol;
use Phel\Lang\UUID;
use Traversable;

use function count;
use function get_debug_type;
use function is_bool;
use function is_float;
use function is_int;
use function is_nan;
use function is_string;
use function sprintf;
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

    private static ?Equalizer $equalizer = null;

    /**
     * Default comparator, the order of `compare` (#4125): `nil` first, then two
     * keys of the same kind by value: numbers exactly, NaN last, strings by
     * bytes, keywords and symbols by namespace then name, UUIDs by their string,
     * and equal maps, sets or other values as 0 (#4148). Two sequential
     * collections compare by their elements, after any other kind (#4111).
     * Any other pair throws `InvalidArgumentException` instead of merging the
     * two keys.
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
        } elseif ($a instanceof Symbol && $b instanceof Symbol) {
            return self::compareSymbols($a, $b);
        }

        return self::compareKinds($a, $b);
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

    /**
     * Every pair the fast paths of {@see self::defaultCompare()} leave: two
     * strings, two keywords or two symbols never get here.
     */
    private static function compareKinds(mixed $a, mixed $b): int
    {
        if ($a === null) {
            return $b === null ? 0 : -1;
        }

        if ($b === null) {
            return 1;
        }

        $order = self::sequentialOrder($a, $b);
        if ($order !== null) {
            return $order;
        }

        $kind = self::kindOf($a);
        if ($kind !== self::kindOf($b)) {
            throw self::incomparable($kind, self::kindOf($b));
        }

        if ($kind === 'number') {
            return NumericOperations::compareExact($a, $b);
        }

        if ($a instanceof UUID && $b instanceof UUID) {
            return strcmp($a->value(), $b->value()) <=> 0;
        }

        if ($a instanceof PersistentMapInterface || $a instanceof PersistentHashSetInterface) {
            return $a->equals($b) ? 0 : throw self::incomparable($kind, $kind);
        }

        if ($kind === 'transient') {
            throw new InvalidArgumentException(sprintf(
                'Cannot compare %s with %s: transient collections are not comparable',
                get_debug_type($a),
                get_debug_type($b),
            ));
        }

        if ($kind === 'bool') {
            return $a <=> $b;
        }

        return self::compareOther($a, $b);
    }

    /**
     * Values of no Phel kind (atoms, fns, vars, PHP objects and arrays) compare
     * 0 when `=` and have no order otherwise, except two dates, which keep PHP's
     * (#4148).
     */
    private static function compareOther(mixed $a, mixed $b): int
    {
        if ($a instanceof DateTimeInterface && $b instanceof DateTimeInterface) {
            return $a <=> $b;
        }

        if ((self::$equalizer ??= new Equalizer())->equals($a, $b)) {
            return 0;
        }

        throw new InvalidArgumentException(sprintf(
            'Cannot compare :%s with :%s',
            PhelType::nameOf($a),
            PhelType::nameOf($b),
        ));
    }

    /**
     * The order of {@see Keyword::compareTo()}: a symbol without a namespace
     * first, then by namespace, then by name.
     */
    private static function compareSymbols(Symbol $a, Symbol $b): int
    {
        $namespaceA = $a->getNamespace();
        $namespaceB = $b->getNamespace();
        if ($namespaceA !== $namespaceB) {
            if ($namespaceA === null) {
                return -1;
            }

            if ($namespaceB === null) {
                return 1;
            }

            return strcmp($namespaceA, $namespaceB) <=> 0;
        }

        return strcmp($a->getName(), $b->getName()) <=> 0;
    }

    /**
     * The kinds of `compare`: values of two different kinds have no order.
     * `nil` and sequential collections are handled before this.
     */
    private static function kindOf(mixed $value): string
    {
        return match (true) {
            is_bool($value) => 'bool',
            is_int($value), is_float($value), $value instanceof BigInt, $value instanceof Ratio, $value instanceof BigDecimal => 'number',
            is_string($value) => 'string',
            $value instanceof Keyword => 'keyword',
            $value instanceof Symbol => 'symbol',
            $value instanceof PersistentMapInterface => 'map',
            $value instanceof PersistentHashSetInterface => 'set',
            $value instanceof UUID => 'uuid',
            $value instanceof TransientVectorInterface,
            $value instanceof TransientMapInterface,
            $value instanceof TransientHashSetInterface => 'transient',
            default => 'other',
        };
    }

    private static function incomparable(string $kindA, string $kindB): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('Cannot compare :%s with :%s', $kindA, $kindB));
    }
}

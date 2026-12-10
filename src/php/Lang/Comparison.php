<?php

declare(strict_types=1);

namespace Phel\Lang;

use DateTimeInterface;
use InvalidArgumentException;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\HashSet\TransientHashSetInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Map\TransientMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\Collections\Vector\TransientVectorInterface;
use Traversable;

use function get_debug_type;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;
use function strcmp;

/**
 * The order of `phel.core/compare`, and with one difference the natural order
 * of sorted maps and sets. The kinds, the rule for each kind and every
 * `Cannot compare` message live here and nowhere else.
 *
 * `nil` sorts first. Two values of the same kind compare by value: numbers
 * exactly across the numeric tower with NaN last, strings by bytes, keywords
 * and symbols by namespace then name, UUIDs by their string, booleans false
 * first, and vectors, lists and seqs element by element with a shorter prefix
 * first. Equal maps, sets and values of no Phel kind compare 0 and have no
 * order otherwise, except two dates, which compare by time. Two different
 * kinds have no order and throw `InvalidArgumentException`.
 *
 * Compiled Phel code calls this class by name: do not rename it.
 */
final class Comparison
{
    private static ?Equalizer $equalizer = null;

    private function __construct() {}

    /**
     * `phel.core/compare`: -1, 0 or 1.
     *
     * @throws InvalidArgumentException when the two values have no order
     */
    public static function compare(mixed $a, mixed $b): int
    {
        if (is_int($a)) {
            if (is_int($b)) {
                return $a <=> $b;
            }
        } elseif (is_string($a)) {
            if (is_string($b)) {
                return strcmp($a, $b) <=> 0;
            }
        } elseif ($a instanceof Keyword && $b instanceof Keyword) {
            return $a->compareTo($b);
        }

        return self::order($a, $b, false);
    }

    /**
     * The natural order of sorted maps and sets: {@see self::compare()}, except
     * that a vector, list or seq sorts after a value of any other kind, at any
     * depth, where `compare` throws (#4111).
     *
     * @internal for `SortedArrayHelper::defaultCompare`, outside the public API
     *
     * @throws InvalidArgumentException when the two values have no order
     */
    public static function compareSequentialLast(mixed $a, mixed $b): int
    {
        return self::order($a, $b, true);
    }

    private static function order(mixed $a, mixed $b, bool $sequentialLast): int
    {
        if ($a === null) {
            return $b === null ? 0 : -1;
        }

        if ($b === null) {
            return 1;
        }

        $kind = self::kindOf($a);
        $otherKind = self::kindOf($b);
        if ($kind !== $otherKind) {
            if ($sequentialLast && ($kind === 'sequential' || $otherKind === 'sequential')) {
                return $kind === 'sequential' ? 1 : -1;
            }

            throw self::incomparable($kind, $otherKind);
        }

        if ($kind === 'number') {
            return NumericOperations::compareExact($a, $b);
        }

        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) <=> 0;
        }

        if ($a instanceof Keyword && $b instanceof Keyword) {
            return $a->compareTo($b);
        }

        if ($a instanceof Symbol && $b instanceof Symbol) {
            return self::compareSymbols($a, $b);
        }

        if (SequentialEquality::isSequential($a) && SequentialEquality::isSequential($b)) {
            // The same instance is one key of a sorted collection without a
            // walk; `compare` always compares the elements.
            return $sequentialLast && $a === $b ? 0 : self::compareSequential($a, $b, $sequentialLast);
        }

        if ($a instanceof PersistentMapInterface || $a instanceof PersistentHashSetInterface) {
            return $a->equals($b) ? 0 : throw self::incomparable($kind, $kind);
        }

        if ($a instanceof UUID && $b instanceof UUID) {
            return strcmp($a->value(), $b->value()) <=> 0;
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
     * Values of two different kinds have no order. `nil` is handled before
     * this.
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
            SequentialEquality::isSequential($value) => 'sequential',
            default => 'other',
        };
    }

    /**
     * Element by element, a shorter prefix first. A loop over the elements and
     * recursion only into nested collections, so a long list cannot overflow
     * the stack.
     *
     * @param Traversable<mixed> $a
     * @param Traversable<mixed> $b
     */
    private static function compareSequential(Traversable $a, Traversable $b, bool $sequentialLast): int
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

            $cmp = self::order($left->current(), $right->current(), $sequentialLast);
            if ($cmp !== 0) {
                return $cmp;
            }

            $left->next();
            $right->next();
        }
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

        throw self::incomparable(PhelType::nameOf($a), PhelType::nameOf($b));
    }

    private static function incomparable(string $kindA, string $kindB): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('Cannot compare :%s with :%s', $kindA, $kindB));
    }
}

<?php

declare(strict_types=1);

namespace Phel\Lang\Collections;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\MapEntry;
use Phel\Lang\Collections\Queue\PersistentQueue;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Eduction;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\IteratorUnwrapper;
use Phel\Lang\SeqInterface;
use Traversable;

/**
 * Clojure's sequential equality, shared by every sequential type so `=`
 * gives the same answer whichever side it dispatches on.
 *
 * Sequential: vectors (sub-vectors included), lists, lazy seqs, chunked
 * seqs, `Cons` cells, queues, map entries and eductions. Two sequentials
 * are equal when their elements are equal in order; type and metadata are
 * ignored. Nothing else (sets, maps, structs, strings, nil, PHP arrays)
 * equals a sequential. An eduction has no `equals()` of its own, so two
 * eductions compare by identity, as in Clojure.
 */
final readonly class SequentialEquality
{
    private function __construct() {}

    /**
     * @psalm-assert-if-true Traversable<mixed> $value
     */
    public static function isSequential(mixed $value): bool
    {
        return ($value instanceof SeqInterface && $value instanceof Traversable)
            || $value instanceof MapEntry
            || $value instanceof PersistentQueue
            || $value instanceof Eduction;
    }

    /**
     * Walks both sides in lockstep and stops at the first unequal element or
     * the first exhausted side, so an infinite seq against a finite one
     * terminates. Two infinite seqs loop forever, as in Clojure.
     *
     * @param Traversable<mixed> $self
     */
    public static function equals(Traversable $self, mixed $other, EqualizerInterface $equalizer): bool
    {
        if ($self === $other) {
            return true;
        }

        if (!self::isSequential($other)
            || !($self instanceof SeqInterface
                || $self instanceof MapEntry
                || $self instanceof PersistentQueue
                || $self instanceof Eduction)
        ) {
            return false;
        }

        $selfCount = self::cheapCount($self);
        if ($selfCount !== null) {
            $otherCount = self::cheapCount($other);
            if ($otherCount !== null && $selfCount !== $otherCount) {
                return false;
            }
        }

        $left = IteratorUnwrapper::unwrap($self);
        $right = IteratorUnwrapper::unwrap($other);
        $left->rewind();
        $right->rewind();

        while (true) {
            $leftValid = $left->valid();
            if ($leftValid !== $right->valid()) {
                return false;
            }

            if (!$leftValid) {
                return true;
            }

            if (!$equalizer->equals($left->current(), $right->current())) {
                return false;
            }

            $left->next();
            $right->next();
        }
    }

    /**
     * Never `instanceof Countable`: lazy seqs and `Cons` are Countable and
     * realize every element to count, which hangs on an infinite seq.
     */
    private static function cheapCount(mixed $value): ?int
    {
        if ($value instanceof PersistentVectorInterface
            || $value instanceof PersistentListInterface
            || $value instanceof PersistentQueue
            || $value instanceof MapEntry
        ) {
            return $value->count();
        }

        return null;
    }
}

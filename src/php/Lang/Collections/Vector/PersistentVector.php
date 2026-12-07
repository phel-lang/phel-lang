<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\Vector;

use NoDiscard;
use Phel\Lang\Collections\Exceptions\IndexOutOfBoundsException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\ValueIdentity;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use RuntimeException;

use Traversable;

use function array_slice;
use function array_values;
use function count;
use function is_array;
use function sprintf;

/**
 * An implementation of a persistent vector inspired
 * by the Clojure implementation of Rich Hickey.
 *
 * The formal name of this vector is 'persistent
 * bit-partitioned vector trie'.
 *
 * A good introduction to this datastructure can be found here:
 * * https://hypirion.com/musings/understanding-persistent-vector-pt-1
 * * https://hypirion.com/musings/understanding-persistent-vector-pt-2
 * * https://hypirion.com/musings/understanding-persistent-vector-pt-3
 * * https://hypirion.com/musings/understanding-clojure-transients
 * * https://hypirion.com/musings/persistent-vector-performance-summarised
 *
 * @template T
 *
 * @extends AbstractPersistentVector<T>
 */
final class PersistentVector extends AbstractPersistentVector
{
    private readonly int $tailSize;

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     * @param int                                       $count The number of elements stored in this vector
     * @param array<int, mixed>                         $root  The root node (holds child nodes or, at the leaf level, values)
     * @param array<int, T>                             $tail  The tail of the vector. This is an optimization
     */
    public function __construct(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        ?PersistentMapInterface $meta,
        private readonly int $count,
        private readonly int $shift,
        private readonly array $root,
        private readonly array $tail,
    ) {
        parent::__construct($hasher, $equalizer, $meta);
        $this->tailSize = count($tail);
    }

    /**
     * @return self<T>
     */
    public static function empty(HasherInterface $hasher, EqualizerInterface $equalizer): self
    {
        return new self($hasher, $equalizer, null, 0, self::SHIFT, [], []);
    }

    /**
     * @template TValue
     *
     * @param array<int, TValue> $values
     *
     * @return PersistentVectorInterface<TValue>
     */
    public static function fromArray(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        array $values,
    ): PersistentVectorInterface {
        if ($values === []) {
            /** @var self<TValue> $empty */
            $empty = self::empty($hasher, $equalizer);
            return $empty;
        }

        if (count($values) <= self::BRANCH_FACTOR) {
            return new self($hasher, $equalizer, null, count($values), self::SHIFT, [], array_values($values));
        }

        /** @var TransientVector<TValue> $tv */
        $tv = TransientVector::empty($hasher, $equalizer);
        foreach ($values as $value) {
            $tv->append($value);
        }

        return $tv->persistent();
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function withMeta(?PersistentMapInterface $meta): static
    {
        return new self($this->hasher, $this->equalizer, $meta, $this->count, $this->shift, $this->root, $this->tail);
    }

    public function count(): int
    {
        return max(0, $this->count);
    }

    /**
     * Appends a value to the vector.
     *
     * Appends are not too much different from updates,
     * except that we have some edge cases where we have to generate nodes in order
     * to fit in a value. Essentially, there are three cases:
     * 1. There is room for a new value in the tail.
     * 2. There is space in the root, but not in the tail.
     * 3. There is not enough space in the current root.
     * (Source: https://hypirion.com/musings/understanding-persistent-vector-pt-1)
     *
     * @param T $value
     *
     * @return self<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function append($value): self
    {
        if ($this->tailSize < self::BRANCH_FACTOR) {
            // There is room for a new value in the tail.
            return new self(
                $this->hasher,
                $this->equalizer,
                $this->meta,
                $this->count + 1,
                $this->shift,
                $this->root,
                [...$this->tail, $value],
            );
        }

        // Tail if full, push into tree
        $tailNode = $this->tail;
        $newShift = $this->shift;
        if ($this->count >> self::SHIFT > (1 << $this->shift)) {
            // overflow root
            $newRoot = [$this->root, $this->newPath($this->shift, $tailNode)];
            $newShift += self::SHIFT;
        } else {
            $newRoot = $this->pushTail($this->shift, $this->root, $tailNode);
        }

        /** @var array<int, array<mixed>> $newRoot */
        return new self(
            $this->hasher,
            $this->equalizer,
            $this->meta,
            $this->count + 1,
            $newShift,
            $newRoot,
            [$value],
        );
    }

    /**
     * Updates the value at position $i with new new value.
     *
     * To update an element, we would have to walk the tree down
     * to the leaf node where the element is placed. While we walk down,
     * we copy the nodes on our path to ensure persistence. When we’ve gotten
     * down to the leaf node, we copy it and replace the value we wanted to
     * replace with the new value. We then return the new vector with the modified path.
     * (Source: https://hypirion.com/musings/understanding-persistent-vector-pt-1)
     *
     * Writing the value an index already holds returns the vector itself, see
     * {@see ValueIdentity}. The inline `===` in front of it keeps the ordinary
     * write, a different value, from paying for the call, and the `is_array`
     * before that keeps `===` off arrays, which it walks instead of comparing
     * by identity (it throws on two recursive ones).
     *
     * @param int $i     the index in the vector
     * @param T   $value The new value
     *
     * @return self<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function update(int $i, $value): self
    {
        if ($i >= 0 && $i < $this->count) {
            if ($i >= $this->tailOffset()) {
                $current = $this->tail[$i & self::INDEX_MASK];
                if (!is_array($value) && $current === $value && ValueIdentity::isSame($current, $value)) {
                    return $this;
                }

                $newTail = $this->tail;
                $newTail[$i & self::INDEX_MASK] = $value;

                return new self(
                    $this->hasher,
                    $this->equalizer,
                    $this->meta,
                    $this->count,
                    $this->shift,
                    $this->root,
                    $newTail,
                );
            }

            /** @var array<int, array<mixed>>|null $updatedRoot */
            $updatedRoot = $this->doUpdate($this->shift, $this->root, $i, $value);
            if ($updatedRoot === null) {
                return $this;
            }

            return new self(
                $this->hasher,
                $this->equalizer,
                $this->meta,
                $this->count,
                $this->shift,
                $updatedRoot,
                $this->tail,
            );
        }

        if ($i === $this->count) {
            return $this->append($value);
        }

        throw new IndexOutOfBoundsException('Index out of bounds');
    }

    /**
     * Gets the value at index $i.
     *
     * @param int $i The index
     *
     * @return T
     */
    public function get(int $i)
    {
        $arr = $this->getArrayForIndex($i);
        return $arr[$i & self::INDEX_MASK];
    }

    /**
     * @return array<int, mixed>
     */
    public function getArrayForIndex(int $i): array
    {
        if ($i >= 0 && $i < $this->count) {
            if ($i >= $this->tailOffset()) {
                return $this->tail;
            }

            /** @var array<int, mixed> $node */
            $node = $this->root;
            for ($level = $this->shift; $level > 0; $level -= self::SHIFT) {
                /** @var array<int, mixed> $node */
                $node = $node[($i >> $level) & self::INDEX_MASK];
            }

            return $node;
        }

        throw new IndexOutOfBoundsException(sprintf('Index %d is not in interval [0, %d)', $i, $this->count));
    }

    /**
     * Removes the last element from the vector and returns the new vector.
     *
     * The solutions for popping isn’t that difficult to grasp either. Popping
     * is similar to appending in that there are three cases:
     * 1. The tail contains more than one element.
     * 2. The tail contains exactly one element (zero after popping).
     * 3. The root node contains exactly one element after popping.
     *
     * @return self<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function pop(): self
    {
        if ($this->count === 0) {
            throw new RuntimeException("Can't pop on empty vector");
        }

        if ($this->count === 1) {
            return self::empty($this->hasher, $this->equalizer)->withMeta($this->meta);
        }

        if ($this->count - $this->tailOffset() > 1) {
            $newTail = array_slice($this->tail, 0, -1);
            return new self(
                $this->hasher,
                $this->equalizer,
                $this->meta,
                $this->count - 1,
                $this->shift,
                $this->root,
                $newTail,
            );
        }

        $newTail = $this->getArrayForIndex($this->count - 2);

        $newRoot = $this->popTail($this->shift, $this->root);
        $newShift = $this->shift;
        $newRoot ??= [];

        if ($this->shift > self::SHIFT && count($newRoot) === 1) {
            $newRoot = $newRoot[0];
            $newShift -= self::SHIFT;
        }

        /**
         * @var array<int, array<mixed>> $newRoot
         * @var self<T>                  $result
         */
        $result = new self(
            $this->hasher,
            $this->equalizer,
            $this->meta,
            $this->count - 1,
            $newShift,
            $newRoot,
            $newTail,
        );

        return $result;
    }

    /**
     * @return array<int, T>
     */
    public function toArray(): array
    {
        $result = [];
        $this->flattenIntoArray($this->root, $this->shift, $result);
        array_push($result, ...$this->tail);

        return $result;
    }

    /**
     * @return Traversable<int, T>
     */
    public function getIterator(): Traversable
    {
        return $this->getRangeIterator(0, $this->count);
    }

    /**
     * @return Traversable<int, T>
     */
    public function getRangeIterator(int $start, int $end): Traversable
    {
        return new RangeIterator($this, $start, $end);
    }

    /**
     * @return SubVector<T>|null
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cdr(): ?SubVector
    {
        if ($this->count <= 1) {
            return null;
        }

        return new SubVector($this->hasher, $this->equalizer, $this->meta, $this, 1, $this->count);
    }

    /**
     * @return TransientVector<T>
     */
    public function asTransient(): TransientVector
    {
        return new TransientVector(
            $this->hasher,
            $this->equalizer,
            $this->count,
            $this->shift,
            $this->root,
            $this->tail,
            $this->meta,
        );
    }

    /**
     * @return PersistentVectorInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cons(mixed $x): PersistentVectorInterface
    {
        /** @var TransientVector<T> $transient */
        $transient = TransientVector::empty($this->hasher, $this->equalizer);
        $transient->append($x);
        foreach ($this as $item) {
            $transient->append($item);
        }

        return $transient->persistent();
    }

    /**
     * @return PersistentVectorInterface<T>
     */
    protected function sliceNormalized(int $start, int $end): PersistentVectorInterface
    {
        return new SubVector($this->hasher, $this->equalizer, $this->meta, $this, $start, $end);
    }

    /**
     * @param array<int, mixed> $parent
     * @param array<int, T>     $tailNode
     *
     * @return array<int, mixed>
     */
    private function pushTail(int $level, array $parent, array $tailNode): array
    {
        $ret = $parent;

        if ($level === self::SHIFT) {
            $ret[] = $tailNode;
            return $ret;
        }

        $subIndex = $this->count - 1 >> $level & self::INDEX_MASK;
        if (count($parent) > $subIndex) {
            /** @var array<int, mixed> $childNode */
            $childNode = $parent[$subIndex];
            $ret[$subIndex] = $this->pushTail($level - self::SHIFT, $childNode, $tailNode);
            return $ret;
        }

        $ret[] = $this->newPath($level - self::SHIFT, $tailNode);

        return $ret;
    }

    /**
     * @param array<int, mixed> $node
     *
     * @return array<int, mixed>
     */
    private function newPath(int $level, array $node): array
    {
        if ($level === 0) {
            return $node;
        }

        return [$this->newPath($level - self::SHIFT, $node)];
    }

    /**
     * @param array<int, mixed> $node
     * @param T                 $value
     *
     * @return array<int, mixed>|null the copied path, or null when the leaf
     *                                already holds `$value` and nothing needs copying
     */
    private function doUpdate(int $level, array $node, int $i, mixed $value): ?array
    {
        $ret = $node;
        if ($level === 0) {
            $current = $node[$i & self::INDEX_MASK];
            if (!is_array($value) && $current === $value && ValueIdentity::isSame($current, $value)) {
                return null;
            }

            $ret[$i & self::INDEX_MASK] = $value;
        } else {
            $subIndex = ($i >> $level) & self::INDEX_MASK;
            /** @var array<int, mixed> $childNode */
            $childNode = $node[$subIndex];
            $child = $this->doUpdate($level - self::SHIFT, $childNode, $i, $value);
            if ($child === null) {
                return null;
            }

            $ret[$subIndex] = $child;
        }

        return $ret;
    }

    /**
     * @param array<int, mixed> $node
     *
     * @return array<int, mixed>|null
     */
    private function popTail(int $level, array $node): ?array
    {
        $subIndex = ($this->count - 2 >> $level) & self::INDEX_MASK;
        if ($level > self::SHIFT) {
            /** @var array<int, mixed> $childNode */
            $childNode = $node[$subIndex];
            $newChild = $this->popTail($level - self::SHIFT, $childNode);
            if ($newChild === null && $subIndex === 0) {
                return null;
            }

            $ret = $node;
            if ($newChild === null) {
                array_pop($ret);
            } else {
                $ret[$subIndex] = $newChild;
            }

            return $ret;
        }

        if ($subIndex === 0) {
            return null;
        }

        $ret = $node;
        array_pop($ret);

        return $ret;
    }

    /**
     * @param array<int, mixed> $node
     * @param array<int, mixed> $targetArr
     */
    private function flattenIntoArray(array $node, int $shift, array &$targetArr): void
    {
        $shift -= self::SHIFT;
        if ($shift >= 0) {
            foreach ($node as $x) {
                /** @var array<int, mixed> $x */
                $this->flattenIntoArray($x, $shift, $targetArr);
            }
        } else {
            foreach ($node as $item) {
                $targetArr[] = $item;
            }
        }
    }

    /**
     * Computes the tail offset of this vector based on the count.
     */
    private function tailOffset(): int
    {
        if ($this->count < self::BRANCH_FACTOR) {
            return 0;
        }

        return $this->count - $this->tailSize;
    }
}

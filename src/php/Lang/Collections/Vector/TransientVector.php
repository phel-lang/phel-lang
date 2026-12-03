<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\Vector;

use InvalidArgumentException;
use Phel\Lang\Collections\Exceptions\IndexOutOfBoundsException;
use Phel\Lang\Collections\Exceptions\MethodNotSupportedException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\TransientStateTrait;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use RuntimeException;

use Stringable;

use function count;
use function is_int;

/**
 * @template T
 *
 * @implements TransientVectorInterface<T>
 */
final class TransientVector implements TransientVectorInterface, Stringable
{
    use TransientStateTrait;

    private int $tailSize;

    /**
     * @param int                                       $count The number of elements inside this vector
     * @param array<int, mixed>                         $root  The root node (holds child nodes or, at the leaf level, values)
     * @param T[]                                       $tail  The tail of the vector. This is an optimization
     * @param PersistentMapInterface<mixed, mixed>|null $meta  Metadata of the vector this transient was
     *                                                         opened from, handed back on `persistent()`
     */
    public function __construct(
        private readonly HasherInterface $hasher,
        private readonly EqualizerInterface $equalizer,
        private int $count,
        private int $shift,
        private array $root,
        private array $tail,
        private readonly ?PersistentMapInterface $meta = null,
    ) {
        $this->tailSize = count($tail);
    }

    public function __toString(): string
    {
        return '<TransientVector count=' . $this->count . '>';
    }

    /**
     * Lookup by integer index so transient vectors remain callable like their
     * persistent counterparts: `((transient [10 20]) 1) ; => 20`.
     *
     * @return T
     */
    public function __invoke(?int $index)
    {
        if ($index === null) {
            throw new InvalidArgumentException('Vector cannot be indexed with nil');
        }

        return $this->get($index);
    }

    /**
     * @return self<T>
     */
    public static function empty(HasherInterface $hasher, EqualizerInterface $equalizer): self
    {
        return new self(
            $hasher,
            $equalizer,
            0,
            self::SHIFT,
            [],
            [],
        );
    }

    /**
     * @template TValue
     *
     * @param array<int, TValue> $array
     *
     * @return self<TValue>
     */
    public static function fromArray(HasherInterface $hasher, EqualizerInterface $equalizer, array $array): self
    {
        /** @var self<TValue> $v */
        $v = self::empty($hasher, $equalizer);
        foreach ($array as $a) {
            $v->append($a);
        }

        return $v;
    }

    public function count(): int
    {
        if (!$this->transientActive) {
            $this->throwTransientSpent();
        }

        return max(0, $this->count);
    }

    /**
     * @return PersistentVectorInterface<T>
     */
    public function persistent(): PersistentVectorInterface
    {
        $this->invalidateTransient();

        return new PersistentVector($this->hasher, $this->equalizer, $this->meta, $this->count, $this->shift, $this->root, $this->tail);
    }

    /**
     * @param T $value
     *
     * @return TransientVectorInterface<T>
     */
    public function append($value): TransientVectorInterface
    {
        $this->ensureTransientActive();

        if ($this->tailSize < self::BRANCH_FACTOR) {
            // There is room for a new value in the tail.
            $this->tail[] = $value;
            ++$this->tailSize;
            ++$this->count;

            return $this;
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

        ++$this->count;
        $this->shift = $newShift;
        /** @var array<int, array<mixed>> $newRoot */
        $this->root = $newRoot;
        $this->tail = [$value];
        $this->tailSize = 1;

        return $this;
    }

    /**
     * @param T $value
     *
     * @return TransientVectorInterface<T>
     */
    public function update(int $i, $value): TransientVectorInterface
    {
        $this->ensureTransientActive();

        if ($i >= 0 && $i < $this->count) {
            if ($i >= $this->tailOffset()) {
                $this->tail[$i & self::INDEX_MASK] = $value;
            } else {
                // Pass the root array directly into the by-reference parameter
                // so it is mutated in place. Copying it into a local first
                // (then writing back) forces a copy-on-write separation of the
                // whole root node on every update — ~2x slower at depth.
                $this->updateInPlace($this->shift, $this->root, $i, $value);
            }

            return $this;
        }

        if ($i === $this->count) {
            return $this->append($value);
        }

        throw new IndexOutOfBoundsException('Index out of bounds');
    }

    /**
     * @return T
     */
    public function get(int $i)
    {
        if (!$this->transientActive) {
            $this->throwTransientSpent();
        }

        $arr = $this->getArrayForIndex($i);
        return $arr[$i & self::INDEX_MASK];
    }

    /**
     * @return TransientVectorInterface<T>
     */
    public function pop(): TransientVectorInterface
    {
        $this->ensureTransientActive();

        if ($this->count === 0) {
            throw new RuntimeException("Can't pop on empty vector");
        }

        if ($this->count === 1) {
            $this->count = 0;
            $this->tail = [];
            $this->tailSize = 0;
            return $this;
        }

        if ($this->tailSize > 1) {
            array_pop($this->tail);
            --$this->tailSize;
            --$this->count;
            return $this;
        }

        $newTail = $this->getArrayForIndex($this->count - 2);

        $newRoot = $this->popTail($this->shift, $this->root);
        $newShift = $this->shift;
        $newRoot ??= [];

        if ($this->shift > self::SHIFT && count($newRoot) === 1) {
            $newRoot = $newRoot[0];
            $newShift -= self::SHIFT;
        }

        /** @var array<int, array<mixed>> $newRoot */
        $this->root = $newRoot;
        $this->shift = $newShift;
        --$this->count;
        $this->tail = $newTail;
        $this->tailSize = count($newTail);

        return $this;
    }

    /**
     * @param int $offset
     *
     * @throws IndexOutOfBoundsException when $offset is outside [0, count)
     *
     * @return T never null for an absent offset: out of range throws
     */
    public function offsetGet($offset): mixed
    {
        return $this->get($offset);
    }

    /**
     * Only an int indexes a vector or list. `contains?` and map
     * destructuring ask with any key, which reads as absent.
     *
     * @psalm-param mixed $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        if (!$this->transientActive) {
            $this->throwTransientSpent();
        }

        return is_int($offset) && $offset >= 0 && $offset < $this->count;
    }

    public function offsetSet($offset, $value): void
    {
        throw new MethodNotSupportedException('Method offsetSet is not supported on VectorSequence');
    }

    public function offsetUnset($offset): void
    {
        throw new MethodNotSupportedException('Method offsetUnset is not supported on VectorSequence');
    }

    public function contains($key): bool
    {
        return $this->offsetExists($key);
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

        if ($level === PersistentVectorInterface::SHIFT) {
            $ret[] = $tailNode;
            return $ret;
        }

        $subIndex = $this->count - 1 >> $level & PersistentVectorInterface::INDEX_MASK;
        if (count($parent) > $subIndex) {
            /** @var array<int, mixed> $childNode */
            $childNode = $parent[$subIndex];
            $ret[$subIndex] = $this->pushTail($level - PersistentVectorInterface::SHIFT, $childNode, $tailNode);
            return $ret;
        }

        $ret[] = $this->newPath($level - PersistentVectorInterface::SHIFT, $tailNode);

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
     * Walks the trie from `$node` (passed by reference) down to the leaf
     * that owns index `$i` and mutates the leaf slot in place. PHP arrays
     * are copy-on-write, so any path nodes still shared with the
     * originating persistent vector get detached automatically on the
     * first mutation at each level; subsequent writes from the same
     * transient mutate directly without re-copying the path. This
     * collapses the per-level array-copy cost the previous `doUpdate`
     * (a persistent-vector path-copy that the persistent `update` uses
     * verbatim) carried on every `assoc!` past the tail offset.
     *
     * @param array<int, mixed> $node
     * @param T                 $value
     */
    private function updateInPlace(int $level, array &$node, int $i, mixed $value): void
    {
        if ($level === 0) {
            $node[$i & self::INDEX_MASK] = $value;
            return;
        }

        $subIndex = ($i >> $level) & self::INDEX_MASK;
        // Pass the child node array directly into the by-reference parameter so
        // PHP binds it in place. Binding it through an explicit `&$node[...]`
        // reference variable first marks the element IS_REF and forces a
        // copy-on-write separation at every trie level (~2x slower on update).
        // The element is always a child array here (level > 0); the type is
        // not expressible without that reference cost.
        /** @phpstan-ignore argument.type */
        $this->updateInPlace($level - self::SHIFT, $node[$subIndex], $i, $value);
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
     * @return list<T>
     */
    private function getArrayForIndex(int $i): array
    {
        if ($i >= 0 && $i < $this->count) {
            if ($i >= $this->tailOffset()) {
                // The tail is built by sequential appends, so it is already a
                // list; copy-on-write assignment keeps this zero-copy (unlike
                // array_values, which always allocates a fresh array).
                /** @var list<T> $tail */
                $tail = $this->tail;
                return $tail;
            }

            /** @var array<int, mixed> $node */
            $node = $this->root;
            for ($level = $this->shift; $level > 0; $level -= self::SHIFT) {
                /** @var array<int, mixed> $node */
                $node = $node[($i >> $level) & self::INDEX_MASK];
            }

            /** @var list<T> $node */
            return $node;
        }

        throw new IndexOutOfBoundsException('Index out of bounds');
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

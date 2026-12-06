<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\Vector;

use InvalidArgumentException;
use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Exceptions\IndexOutOfBoundsException;
use Phel\Lang\Collections\Exceptions\MethodNotSupportedException;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\MapEntry;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;

use Phel\Lang\IteratorUnwrapper;
use Traversable;

use function is_int;

/**
 * @template T
 *
 * @implements PersistentVectorInterface<T>
 *
 * @extends AbstractType<PersistentVector<T>>
 */
abstract class AbstractPersistentVector extends AbstractType implements PersistentVectorInterface
{
    private ?int $hashCache = null;

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    public function __construct(
        protected HasherInterface $hasher,
        protected EqualizerInterface $equalizer,
        protected ?PersistentMapInterface $meta,
    ) {}

    /**
     * @return T
     */
    public function __invoke(?int $index)
    {
        if ($index === null) {
            throw new InvalidArgumentException('Vector cannot be indexed with nil');
        }

        return $this->get($index);
    }

    public function first()
    {
        if ($this->count() > 0) {
            return $this->get(0);
        }

        return null;
    }

    /**
     * @return PersistentVectorInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function rest()
    {
        $cdr = $this->cdr();
        if ($cdr !== null) {
            return $cdr;
        }

        /** @var PersistentVector<T> $empty */
        $empty = PersistentVector::empty($this->hasher, $this->equalizer);
        return $empty;
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getMeta(): ?PersistentMapInterface
    {
        return $this->meta;
    }

    public function hash(): int
    {
        if ($this->hashCache !== null) {
            return $this->hashCache;
        }

        return $this->hashCache = $this->hasher->orderedHash($this);
    }

    public function equals(mixed $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if ($other instanceof PersistentVectorInterface) {
            if ($this->count() !== $other->count()) {
                return false;
            }

            // Walk both vectors in lockstep with their chunk-aware
            // iterators (amortized O(1) per element — the same path
            // `hash()` uses) instead of repeated O(log32 n) `get()`
            // trie descents. The count check above guarantees both
            // iterators stay valid over the same index range.
            $thisIterator = IteratorUnwrapper::unwrap($this->getIterator());
            $otherIterator = IteratorUnwrapper::unwrap($other->getIterator());
            while ($thisIterator->valid()) {
                if (!$this->equalizer->equals($thisIterator->current(), $otherIterator->current())) {
                    return false;
                }

                $thisIterator->next();
                $otherIterator->next();
            }

            return true;
        }

        if ($other instanceof PersistentListInterface) {
            if ($this->count() !== $other->count()) {
                return false;
            }

            $node = $other;
            foreach ($this->toArray() as $value) {
                if (!$this->equalizer->equals($value, $node->first())) {
                    return false;
                }

                $node = $node->pop();
            }

            return true;
        }

        if ($other instanceof MapEntry) {
            return $this->count() === 2
                && $this->equalizer->equals($this->get(0), $other->key())
                && $this->equalizer->equals($this->get(1), $other->value());
        }

        if (!$other instanceof Traversable
            || $other instanceof PersistentHashSetInterface
            || $other instanceof PersistentMapInterface
        ) {
            return false;
        }

        return SequentialEquality::equals($this, $other, $this->equalizer);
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
        return is_int($offset) && $offset >= 0 && $offset < $this->count();
    }

    public function offsetSet($offset, $value): void
    {
        throw new MethodNotSupportedException('Method offsetSet is not supported on VectorSequence');
    }

    public function offsetUnset($offset): void
    {
        throw new MethodNotSupportedException('Method offsetUnset is not supported on VectorSequence');
    }

    /**
     * @return PersistentVectorInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function push(mixed $x): PersistentVectorInterface
    {
        return $this->append($x);
    }

    /**
     * Concatenates a value to the data structure.
     *
     * @param iterable<mixed> $xs The value to concatenate
     *
     * @return PersistentVectorInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function concat($xs)
    {
        if ($this instanceof PersistentVector) {
            /** @var PersistentVector<T> $self */
            $self = $this;
            $tv = $self->asTransient();
            foreach ($xs as $x) {
                $tv->append($x);
            }

            return $tv->persistent();
        }

        $result = $this;
        foreach ($xs as $x) {
            $result = $result->append($x);
        }

        return $result;
    }

    /**
     * Returns the elements in the selected range.
     *
     * @param int  $offset first index to keep; a negative one counts from the end
     * @param ?int $length how many elements to keep; null keeps the rest, a negative one keeps the count plus `$length`
     *
     * @return PersistentVectorInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function slice(int $offset = 0, ?int $length = null): PersistentVectorInterface
    {
        $count = $this->count();

        $normalizedOffset = $offset < 0 ? $count + $offset : $offset;
        $normalizedLength = $length && $length < 0 ? $count + $length : $length;
        $normalizedLength ??= $count;

        $start = max(0, $normalizedOffset);
        $end = min($start + $normalizedLength, $count);

        if ($start >= $count || $start - $end === 0) {
            /** @var PersistentVector<T> $empty */
            $empty = PersistentVector::empty($this->hasher, $this->equalizer);
            return $empty;
        }

        return $this->sliceNormalized($start, $end);
    }

    public function contains($key): bool
    {
        return $this->offsetExists($key);
    }

    /**
     * @return PersistentVectorInterface<T>
     */
    abstract protected function sliceNormalized(int $start, int $end): PersistentVectorInterface;
}

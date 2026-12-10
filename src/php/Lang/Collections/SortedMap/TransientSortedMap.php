<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\SortedMap;

use Closure;
use Phel\Lang\Collections\Exceptions\MethodNotSupportedException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Map\TransientMapInterface;
use Phel\Lang\Collections\TransientStateTrait;
use Phel\Lang\Collections\ValueIdentity;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;

use function count;

/**
 * @template TKey
 * @template TValue
 *
 * @implements TransientMapInterface<TKey, TValue>
 */
final class TransientSortedMap implements TransientMapInterface
{
    use TransientStateTrait;

    /** @var Closure(mixed, mixed): int */
    private readonly Closure $effectiveComparator;

    /**
     * @param array<int, mixed>                         $array          Flat [k, v, k, v, ...] in sorted key order
     * @param ?Closure(mixed, mixed): (bool|int)        $userComparator Original user comparator (null = natural
     *                                                                  order). `(sorted-map-by < ...)` passes a
     *                                                                  predicate, hence the `bool` arm.
     * @param PersistentMapInterface<mixed, mixed>|null $meta           Metadata of the map this transient was
     *                                                                  opened from, handed back on `persistent()`
     */
    public function __construct(
        private readonly HasherInterface $hasher,
        private readonly EqualizerInterface $equalizer,
        private array $array,
        private readonly ?Closure $userComparator = null,
        private readonly ?PersistentMapInterface $meta = null,
    ) {
        $this->effectiveComparator = SortedArrayHelper::adaptForBinarySearch(
            SortedArrayHelper::resolveComparator($userComparator),
        );
    }

    public function contains($key): bool
    {
        return SortedArrayHelper::lookup($this->array, $key, $this->effectiveComparator, !$this->userComparator instanceof Closure) >= 0;
    }

    /**
     * @param TKey   $key
     * @param TValue $value
     *
     * @return self<TKey, TValue>
     */
    public function put($key, $value): self
    {
        $this->ensureTransientActive();
        $idx = SortedArrayHelper::binarySearch($this->array, $key, $this->effectiveComparator);

        if ($idx >= 0) {
            // Not writing keeps `$array` shared with the map this transient was
            // opened from: the first write, even of the same value, copies all of it.
            if (ValueIdentity::isSame($this->array[$idx + 1], $value)) {
                return $this;
            }

            $this->array[$idx + 1] = $value;

            return $this;
        }

        $insertAt = -($idx + 1);
        array_splice($this->array, $insertAt, 0, [$key, $value]);

        return $this;
    }

    /**
     * @param TKey $key
     *
     * @return self<TKey, TValue>
     */
    public function remove($key): self
    {
        $this->ensureTransientActive();
        $idx = SortedArrayHelper::lookup($this->array, $key, $this->effectiveComparator, !$this->userComparator instanceof Closure);

        if ($idx < 0) {
            return $this;
        }

        array_splice($this->array, $idx, 2);

        return $this;
    }

    public function find($key)
    {
        $idx = SortedArrayHelper::lookup($this->array, $key, $this->effectiveComparator, !$this->userComparator instanceof Closure);
        if ($idx < 0) {
            return null;
        }

        return $this->array[$idx + 1];
    }

    public function count(): int
    {
        return max(0, intdiv(count($this->array), 2));
    }

    /**
     * @param TKey $offset
     *
     * @return TValue|null
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->find($offset);
    }

    /**
     * @param TKey $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->contains($offset);
    }

    public function offsetSet($offset, $value): void
    {
        throw new MethodNotSupportedException('Method offsetSet is not supported on TransientSortedMap');
    }

    public function offsetUnset($offset): void
    {
        throw new MethodNotSupportedException('Method offsetUnset is not supported on TransientSortedMap');
    }

    public function persistent(): PersistentMapInterface
    {
        $this->invalidateTransient();

        /** @var PersistentSortedMap<TKey, TValue> $result */
        $result = new PersistentSortedMap($this->hasher, $this->equalizer, $this->meta, $this->array, $this->userComparator);

        return $result;
    }
}

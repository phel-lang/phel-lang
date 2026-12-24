<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\HashSet;

use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Map\TransientMapInterface;
use Phel\Lang\HasherInterface;
use RuntimeException;
use Stringable;

/**
 * Shared behaviour of the transient set flavours: both are a thin facade over a
 * transient map that stores each member as its own key. Subclasses decide only
 * how they print and which persistent set they freeze into; the ordering lives
 * entirely in the backing map.
 *
 * @template TValue
 *
 * @implements TransientHashSetInterface<TValue>
 */
abstract readonly class AbstractTransientSet implements TransientHashSetInterface, Stringable
{
    /**
     * @param TransientMapInterface<TValue, TValue>     $transientMap
     * @param PersistentMapInterface<mixed, mixed>|null $meta         Metadata of the set this transient was
     *                                                                opened from, handed back on `persistent()`.
     *                                                                A set stores its own meta, not the backing
     *                                                                map's, so it has to travel separately.
     */
    public function __construct(
        protected HasherInterface $hasher,
        protected TransientMapInterface $transientMap,
        protected ?PersistentMapInterface $meta = null,
    ) {}

    abstract public function __toString(): string;

    /**
     * Membership lookup so transient sets remain callable like their persistent
     * counterparts: `((transient #{:a}) :a) ; => :a`, else `nil`.
     *
     * @param TValue $key
     *
     * @return TValue|null
     */
    public function __invoke(mixed $key): mixed
    {
        return $this->transientMap->find($key);
    }

    public function count(): int
    {
        return $this->transientMap->count();
    }

    /**
     * @param TValue $key
     */
    public function contains($key): bool
    {
        return $this->transientMap->contains($key);
    }

    /**
     * @param TValue $value
     *
     * @return TransientHashSetInterface<TValue>
     */
    public function add($value): TransientHashSetInterface
    {
        if (!$this->transientMap->contains($value)) {
            $this->transientMap->put($value, $value);
        }

        return $this;
    }

    /**
     * @param TValue $value
     *
     * @return TransientHashSetInterface<TValue>
     */
    public function remove($value): TransientHashSetInterface
    {
        $this->transientMap->remove($value);

        return $this;
    }

    /**
     * @return PersistentHashSetInterface<TValue>
     */
    abstract public function persistent(): PersistentHashSetInterface;

    /**
     * The count `__toString` shows. Printing must not throw, because error
     * reports print a set that `persistent()` has already spent.
     */
    protected function displayCount(): string
    {
        try {
            return (string) $this->transientMap->count();
        } catch (RuntimeException) {
            return '?';
        }
    }
}

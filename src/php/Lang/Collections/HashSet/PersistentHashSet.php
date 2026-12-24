<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\HashSet;

use NoDiscard;
use Phel\Lang\Collections\Map\PersistentMapInterface;

/**
 * @template TValue
 *
 * @extends AbstractPersistentSet<TValue>
 */
final class PersistentHashSet extends AbstractPersistentSet
{
    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function withMeta(?PersistentMapInterface $meta): static
    {
        return new self($this->hasher, $meta, $this->map);
    }

    /**
     * @param TValue $value
     *
     * @return PersistentHashSetInterface<TValue>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function add($value): PersistentHashSetInterface
    {
        $newMap = $this->map->put($value, $value);
        // An equal element is there already, and a set keeps the one it has.
        if ($newMap->count() === $this->map->count()) {
            return $this;
        }

        return new self($this->hasher, $this->meta, $newMap);
    }

    /**
     * @param TValue $value
     *
     * @return PersistentHashSetInterface<TValue>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function remove($value): PersistentHashSetInterface
    {
        $newMap = $this->map->remove($value);
        if ($newMap === $this->map) {
            return $this;
        }

        return new self($this->hasher, $this->meta, $newMap);
    }

    /**
     * @return TransientHashSet<TValue>
     */
    public function asTransient(): TransientHashSet
    {
        return new TransientHashSet($this->hasher, $this->map->asTransient(), $this->meta);
    }
}

<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\Map;

use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Exceptions\MethodNotSupportedException;
use Phel\Lang\Collections\Struct\AbstractPersistentStruct;
use Phel\Lang\EqualizerInterface;

use Phel\Lang\HasherInterface;

use function func_num_args;
use function is_float;
use function is_nan;

/**
 * @template TKey
 * @template TValue
 *
 * @implements PersistentMapInterface<TKey, TValue>
 *
 * @extends AbstractType<AbstractPersistentMap<TKey, TValue>>
 */
abstract class AbstractPersistentMap extends AbstractType implements PersistentMapInterface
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
     * Takes a default as second argument, for a key that is not there: a stored
     * nil is a value. It is not in the signature, because a struct may declare
     * an `__invoke($x)` of its own, which PHP would then reject.
     *
     * @param TKey $key
     *
     * @return mixed
     */
    public function __invoke(mixed $key)
    {
        if (func_num_args() > 1 && !$this->contains($key)) {
            return func_get_arg(1);
        }

        return $this->find($key);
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

        return $this->hashCache = $this->hasher->unorderedKeyedHash($this);
    }

    public function equals(mixed $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if (!$other instanceof PersistentMapInterface) {
            return false;
        }

        if (($this instanceof AbstractPersistentStruct) !== ($other instanceof AbstractPersistentStruct)) {
            return false;
        }

        if ($this->count() !== $other->count()) {
            return false;
        }

        foreach ($this as $key => $value) {
            // A NaN key is never `=` to itself, so a map carrying one is
            // unequal to any distinct map (identical maps short-circuit via
            // `===` before reaching here). Key *lookup* still matches NaN.
            if (is_float($key) && is_nan($key)) {
                return false;
            }

            if (!$other->contains($key)) {
                return false;
            }

            if (!$this->equalizer->equals($value, $other->find($key))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Folds the other map in one `put()` at a time. This works for every
     * implementation, including those with no transient at all (a struct's
     * `asTransient()` throws), and it threads the receiver's metadata through
     * each copy. Implementations backed by a real transient trade the
     * short-circuit on an empty `$other` for fewer allocations via
     * `TransientMergeStrategyTrait`; they keep the metadata just the same.
     *
     * @param PersistentMapInterface<TKey, TValue> $other
     *
     * @return PersistentMapInterface<TKey, TValue>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function merge(PersistentMapInterface $other): PersistentMapInterface
    {
        $result = $this;
        foreach ($other as $key => $value) {
            $result = $result->put($key, $value);
        }

        return $result;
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
        throw new MethodNotSupportedException('Method offsetSet is not supported on PersistentMap');
    }

    public function offsetUnset($offset): void
    {
        throw new MethodNotSupportedException('Method offsetUnset is not supported on PersistentMap');
    }

    /**
     * For a subclass whose entries can change in place, such as a struct
     * field marked mutable.
     */
    protected function forgetHash(): void
    {
        $this->hashCache = null;
    }
}

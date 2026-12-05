<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\Map;

use ArrayAccess;
use Countable;
use IteratorAggregate;
use NoDiscard;
use Phel\Lang\CdrInterface;
use Phel\Lang\Collections\Exceptions\MethodNotSupportedException;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\ContainsInterface;
use Phel\Lang\CopyLocationFromTrait;
use Phel\Lang\FirstInterface;
use Phel\Lang\SourceLocation;
use Phel\Lang\TypeFactory;
use Phel\Lang\TypeInterface;
use Stringable;

use Traversable;

use function get_debug_type;
use function is_bool;
use function is_scalar;
use function is_string;
use function sprintf;

/**
 * Typed two-element entry returned by map iteration helpers.
 *
 * Sequential: equal to any sequential value with the same two elements
 * (a `[k v]` vector, a list, a seq), so callers that destructure `[k v]`
 * keep working; `(map-entry? x)` distinguishes a real entry from a
 * coincidental 2-vector.
 *
 * @implements IteratorAggregate<int, mixed>
 * @implements ArrayAccess<int, mixed>
 * @implements ContainsInterface<mixed>
 * @implements FirstInterface<mixed>
 * @implements CdrInterface<PersistentVectorInterface<mixed>>
 */
final readonly class MapEntry implements TypeInterface, Stringable, Countable, IteratorAggregate, ArrayAccess, ContainsInterface, FirstInterface, CdrInterface
{
    use CopyLocationFromTrait;

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    private function __construct(
        private mixed $key,
        private mixed $value,
        private ?PersistentMapInterface $meta = null,
        private ?SourceLocation $startLocation = null,
        private ?SourceLocation $endLocation = null,
    ) {}

    public function __toString(): string
    {
        return sprintf('[%s %s]', $this->render($this->key), $this->render($this->value));
    }

    public static function create(mixed $key, mixed $value): self
    {
        return new self($key, $value);
    }

    public function key(): mixed
    {
        return $this->key;
    }

    public function value(): mixed
    {
        return $this->value;
    }

    public function count(): int
    {
        return 2;
    }

    /**
     * Index 0 is the key and index 1 the value, as on `[k v]`. Any other
     * key, a non-int one included, is absent.
     */
    public function contains(mixed $key): bool
    {
        return $key === 0 || $key === 1;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->contains($offset);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return match ($offset) {
            0 => $this->key,
            1 => $this->value,
            default => null,
        };
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new MethodNotSupportedException('Method offsetSet is not supported on MapEntry');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new MethodNotSupportedException('Method offsetUnset is not supported on MapEntry');
    }

    /**
     * @return Traversable<int, mixed>
     */
    public function getIterator(): Traversable
    {
        yield $this->key;
        yield $this->value;
    }

    public function first(): mixed
    {
        return $this->key;
    }

    /**
     * Returns the rest of the entry as a single-element vector containing
     * the value, mirroring `(next [k v])` on a 2-vector. Lets destructuring
     * `[a b]` bind `b` to the value.
     */
    /**
     * @return PersistentVectorInterface<mixed>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cdr(): PersistentVectorInterface
    {
        return TypeFactory::getInstance()->persistentVectorFromArray([$this->value]);
    }

    public function equals(mixed $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if ($other instanceof self) {
            return $this->pairEquals($other->key, $other->value);
        }

        if ($other instanceof PersistentVectorInterface) {
            return $other->count() === 2 && $this->pairEquals($other->get(0), $other->get(1));
        }

        if (!$other instanceof Traversable) {
            return false;
        }

        return SequentialEquality::equals($this, $other, TypeFactory::getInstance()->getEqualizer());
    }

    public function hash(): int
    {
        return TypeFactory::getInstance()
            ->persistentVectorFromArray([$this->key, $this->value])
            ->hash();
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getMeta(): ?PersistentMapInterface
    {
        return $this->meta;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function withMeta(?PersistentMapInterface $meta): static
    {
        return new self($this->key, $this->value, $meta, $this->startLocation, $this->endLocation);
    }

    public function setStartLocation(?SourceLocation $startLocation): static
    {
        return new self($this->key, $this->value, $this->meta, $startLocation, $this->endLocation);
    }

    public function setEndLocation(?SourceLocation $endLocation): static
    {
        return new self($this->key, $this->value, $this->meta, $this->startLocation, $endLocation);
    }

    public function getStartLocation(): ?SourceLocation
    {
        return $this->startLocation;
    }

    public function getEndLocation(): ?SourceLocation
    {
        return $this->endLocation;
    }

    /**
     * Identity answers most comparisons without fetching the equalizer.
     */
    private function pairEquals(mixed $key, mixed $value): bool
    {
        if ($this->key === $key && $this->value === $value) {
            return true;
        }

        $equalizer = TypeFactory::getInstance()->getEqualizer();

        return $equalizer->equals($this->key, $key) && $equalizer->equals($this->value, $value);
    }

    private function render(mixed $value): string
    {
        if (is_string($value)) {
            return '"' . $value . '"';
        }

        if ($value === null) {
            return 'nil';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        return get_debug_type($value);
    }
}

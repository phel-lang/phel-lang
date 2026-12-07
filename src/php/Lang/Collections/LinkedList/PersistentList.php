<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LinkedList;

use Exception;
use InvalidArgumentException;
use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Exceptions\IndexOutOfBoundsException;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;

use Traversable;

use function count;
use function is_int;
use function is_object;

/**
 * @template T
 *
 * @implements PersistentListInterface<T>
 *
 * @extends AbstractType<PersistentListInterface<T>>
 *
 * @psalm-consistent-templates
 *
 * @final open only for the internal ReleaseAnchorList
 */
class PersistentList extends AbstractType implements PersistentListInterface
{
    private const int RELEASE_ANCHOR_SPACING = 1024;

    private ?int $hashCache = null;

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     * @param T                                         $first
     * @param PersistentListInterface<T>                $rest
     */
    final public function __construct(
        private readonly HasherInterface $hasher,
        private readonly EqualizerInterface $equalizer,
        private readonly ?PersistentMapInterface $meta,
        private readonly mixed $first,
        private $rest,
        private readonly int $count,
        private readonly bool $isList = true,
    ) {}

    /**
     * @return T
     */
    public function __invoke(?int $index)
    {
        if ($index === null) {
            throw new InvalidArgumentException('List cannot be indexed with nil');
        }

        return $this->get($index);
    }

    /**
     * @return EmptyList<T>
     */
    public static function empty(HasherInterface $hasher, EqualizerInterface $equalizer, bool $isList = true): PersistentListInterface
    {
        /** @var EmptyList<T> $result */
        $result = new EmptyList($hasher, $equalizer, null, $isList);

        return $result;
    }

    /**
     * @param array<int, mixed> $values
     *
     * @return PersistentListInterface<mixed>
     */
    public static function fromArray(HasherInterface $hasher, EqualizerInterface $equalizer, array $values, bool $isList = true): PersistentListInterface
    {
        if ($values === []) {
            return self::empty($hasher, $equalizer, $isList);
        }

        if (!array_is_list($values)) {
            $values = array_values($values);
        }

        $result = self::empty($hasher, $equalizer, $isList);
        for ($i = count($values) - 1; $i >= 0; --$i) {
            $result = $result->prepend($values[$i]);
        }

        return $result;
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
        return new static($this->hasher, $this->equalizer, $meta, $this->first, $this->rest, $this->count, $this->isList);
    }

    public function isList(): bool
    {
        return $this->isList;
    }

    /**
     * @param T $value
     *
     * @return PersistentListInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function prepend($value): PersistentListInterface
    {
        $count = $this->count + 1;
        // Bounds the engine's recursive release at RELEASE_ANCHOR_SPACING plain cells.
        if ($count % self::RELEASE_ANCHOR_SPACING === 0) {
            return ReleaseAnchorList::anchor($this->hasher, $this->equalizer, $this->meta, $value, $this, $count, $this->isList);
        }

        return new self($this->hasher, $this->equalizer, $this->meta, $value, $this, $count, $this->isList);
    }

    /**
     * @return PersistentListInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function pop(): PersistentListInterface
    {
        if ($this->count === 1) {
            return $this->rest->withMeta($this->meta);
        }

        return $this->rest;
    }

    public function count(): int
    {
        return max(0, $this->count);
    }

    /**
     * @throws IndexOutOfBoundsException
     *
     * @return T
     */
    public function get(int $i)
    {
        if ($i < 0 || $i >= $this->count) {
            throw new IndexOutOfBoundsException('Index out of bounds');
        }

        $list = $this;
        for ($j = 0; $j < $i; ++$j) {
            $list = $list->rest();
        }

        /** @var T $result */
        $result = $list->first();
        return $result;
    }

    public function equals(mixed $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if (!is_object($other)
            || $other instanceof PersistentHashSetInterface
            || $other instanceof PersistentMapInterface
            || !SequentialEquality::isSequential($other)
        ) {
            return false;
        }

        $node = $this;
        $visited = 0;
        foreach ($other as $rightValue) {
            if (!$node instanceof PersistentListInterface) {
                return false;
            }

            if (!$this->equalizer->equals($node->first(), $rightValue)) {
                return false;
            }

            $node = $node->cdr();
            ++$visited;
        }

        return $visited === $this->count;
    }

    public function hash(): int
    {
        if ($this->hashCache !== null) {
            return $this->hashCache;
        }

        return $this->hashCache = $this->hasher->orderedHash($this);
    }

    /**
     * @return Traversable<T>
     */
    public function getIterator(): Traversable
    {
        for ($s = $this; $s !== null; $s = $s->cdr()) {
            /**
             * @var PersistentList<T> $s
             * @var T                 $first
             */
            $first = $s->first();
            yield $first;
        }
    }

    public function first()
    {
        return $this->first;
    }

    /**
     * @return PersistentListInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function rest()
    {
        return $this->rest;
    }

    /**
     * @return PersistentListInterface<T>|null
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cdr()
    {
        if ($this->count === 1) {
            return null;
        }

        return $this->rest;
    }

    /**
     * @return list<T>
     */
    public function toArray(): array
    {
        return array_values(iterator_to_array($this->getIterator()));
    }

    /**
     * Concatenates a value to the data structure.
     *
     * @param array<int, mixed> $xs The value to concatenate
     *
     * @return PersistentListInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function concat($xs): PersistentListInterface
    {
        /** @var PersistentListInterface<T> $result */
        $result = self::fromArray($this->hasher, $this->equalizer, [...$this->toArray(), ...$xs], $this->isList);

        return $result;
    }

    /**
     * @return PersistentListInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cons(mixed $x): PersistentListInterface
    {
        return $this->prepend($x);
    }

    /**
     * Only an int indexes a vector or list. `contains?` and map
     * destructuring ask with any key, which reads as absent.
     *
     * @psalm-param mixed $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && $offset >= 0 && $offset < $this->count;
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

    public function offsetSet($offset, $value): void
    {
        throw new Exception('offsetSet not supported on lists');
    }

    public function offsetUnset($offset): void
    {
        throw new Exception('offsetUnset not supported on lists');
    }

    public function contains($key): bool
    {
        return $this->offsetExists($key);
    }

    /**
     * @internal
     *
     * @return PersistentListInterface<T>
     */
    protected function detachRest(): PersistentListInterface
    {
        $rest = $this->rest;
        unset($this->rest);

        return $rest;
    }
}

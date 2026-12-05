<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Countable;
use IteratorAggregate;
use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\ConsInterface;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use Phel\Lang\Seq;
use Phel\Lang\SeqInterface;
use Traversable;

use function count;

/**
 * A realized cons cell: a concrete head paired with a lazy tail, matching
 * Clojure's `clojure.lang.Cons` and `(next some-lazy-seq)` contract.
 * Returned by `LazySeq::nextSeq()` and `ChunkedSeq::nextSeq()` so callers
 * receive a seq view that is not itself a `LazySeqInterface`.
 *
 * @template T
 *
 * @implements SeqInterface<T, LazySeqInterface>
 * @implements ConsInterface<Cons<T>>
 * @implements IteratorAggregate<int, T>
 *
 * @extends AbstractType<SeqInterface<T, LazySeqInterface>>
 */
final class Cons extends AbstractType implements SeqInterface, ConsInterface, Countable, IteratorAggregate
{
    private ?int $hashCache = null;

    /**
     * @param T                                         $first
     * @param LazySeqInterface<T>                       $rest
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    public function __construct(
        private readonly HasherInterface $hasher,
        private readonly EqualizerInterface $equalizer,
        private readonly mixed $first,
        private readonly LazySeqInterface $rest,
        private ?PersistentMapInterface $meta = null,
    ) {}

    /**
     * @return T
     */
    public function first(): mixed
    {
        return $this->first;
    }

    /**
     * @return LazySeqInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cdr(): LazySeqInterface
    {
        return $this->rest;
    }

    /**
     * @return LazySeqInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function rest(): LazySeqInterface
    {
        return $this->rest;
    }

    /**
     * Prepends `$x` without realizing anything: the new cell's tail is a lazy
     * seq already realized to this cell. Like Clojure's `(cons x seq)`, the
     * result carries no metadata.
     *
     * @param T $x
     *
     * @return Cons<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cons(mixed $x): self
    {
        /** @var LazySeq<T> $tail */
        $tail = LazySeq::fromCons($this->hasher, $this->equalizer, $this);

        return new self($this->hasher, $this->equalizer, $x, $tail);
    }

    /**
     * Builds a realized cons cell from a lazy `$cdr` by forcing one element
     * of the head. Returns `null` when `$cdr` is null or empty. Shared
     * helper for `LazySeq::nextSeq()`, `ChunkedSeq::nextSeq()`, and
     * `Cons::nextSeq()`.
     *
     * @param LazySeqInterface<mixed>|null $cdr
     *
     * @return self<mixed>|null
     */
    public static function fromCdr(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        ?LazySeqInterface $cdr,
    ): ?self {
        if (!$cdr instanceof LazySeqInterface) {
            return null;
        }

        // A nil head does not end the sequence (#3451): only a cdr that yields
        // nothing does, and that probe pulls one element.
        $head = $cdr->first();
        // As Clojure's `(seq lazy)`: a tail realized to a cell is that cell,
        // metadata included.
        if ($cdr instanceof LazySeq && ($cell = $cdr->realizedCell()) instanceof self) {
            return $cell;
        }

        if ($head === null && Seq::isEmpty($cdr)) {
            return null;
        }

        /** @var LazySeqInterface<mixed> $tail */
        $tail = $cdr->cdr() ?? LazySeq::empty($hasher, $equalizer);

        return new self($hasher, $equalizer, $head, $tail);
    }

    /**
     * Returns the next realized cons cell (head + lazy tail) or `null` when
     * the lazy tail is exhausted. The returned cell's head is the tail's
     * first element so callers do not skip an item.
     *
     * @return Cons<T>|null
     */
    public function nextSeq(): ?self
    {
        /** @var self<T>|null $next */
        $next = self::fromCdr($this->hasher, $this->equalizer, $this->rest);

        return $next;
    }

    /**
     * Realizes the tail, which keeps it cached like the seq it came from.
     */
    public function count(): int
    {
        return 1 + count($this->rest->toArray());
    }

    /**
     * Realizes the entire sequence eagerly.
     *
     * @return array<int, T>
     */
    public function toArray(): array
    {
        $result = [$this->first];
        foreach ($this->walkTail() as $value) {
            $result[] = $value;
        }

        return $result;
    }

    /**
     * @return Traversable<int, T>
     */
    public function getIterator(): Traversable
    {
        yield $this->first;
        foreach ($this->walkTail() as $value) {
            yield $value;
        }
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
        $clone = clone $this;
        $clone->meta = $meta;

        return $clone;
    }

    public function equals(mixed $other): bool
    {
        return SequentialEquality::equals($this, $other, $this->equalizer);
    }

    public function hash(): int
    {
        $this->hashCache ??= $this->hasher->orderedHash($this);

        return $this->hashCache;
    }

    /**
     * Walks the lazy tail one cell at a time without forcing past the
     * elements the caller actually consumes.
     *
     * @return iterable<int, T>
     */
    private function walkTail(): iterable
    {
        // `$this->rest` is a non-nullable `LazySeqInterface` and `$current` only
        // ever advances to another one, so the walk ends on the returns below.
        $current = $this->rest;
        while (true) {
            $head = $current->first();
            if ($head === null && Seq::isEmpty($current)) {
                return;
            }

            /** @var T $head */
            yield $head;

            $next = $current->cdr();
            if (!$next instanceof LazySeqInterface) {
                return;
            }

            $current = $next;
        }
    }
}

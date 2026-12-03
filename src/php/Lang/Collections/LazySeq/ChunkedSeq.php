<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Countable;
use Generator;
use IteratorAggregate;
use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use Phel\Lang\SeqInterface;

use Traversable;

use function array_slice;
use function count;

/**
 * A chunked lazy sequence that realizes elements in batches for better performance.
 * Instead of realizing one element at a time, ChunkedSeq realizes chunks of
 * elements (default 32) which significantly improves performance for most operations.
 *
 * @template T
 *
 * @implements LazySeqInterface<T>
 * @implements IteratorAggregate<int, T>
 *
 * @extends AbstractType<LazySeqInterface<T>>
 */
final class ChunkedSeq extends AbstractType implements LazySeqInterface, Countable, IteratorAggregate
{
    /**
     * @param Chunk<T>                                  $chunk The current chunk of realized values
     * @param MemoizedThunk|null                        $thunk A memoized thunk that produces the rest of the sequence
     * @param PersistentMapInterface<mixed, mixed>|null $meta  Metadata for this sequence
     */
    public function __construct(
        private readonly HasherInterface $hasher,
        private readonly EqualizerInterface $equalizer,
        private readonly Chunk $chunk,
        private readonly ?MemoizedThunk $thunk,
        private readonly ?PersistentMapInterface $meta = null,
    ) {}

    /**
     * Creates a ChunkedSeq from a Generator, realizing elements in chunks.
     *
     * @template TValue
     *
     * @param Generator<int, TValue>                    $generator
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return ChunkedSeq<TValue>|null
     */
    public static function fromGenerator(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        Generator $generator,
        int $chunkSize = LazySeqConfig::FIRST_CHUNK_SIZE,
        ?PersistentMapInterface $meta = null,
    ): ?self {
        $values = [];

        while ($generator->valid() && count($values) < $chunkSize) {
            /** @var TValue $value valid() was checked, so this is a yielded value. */
            $value = $generator->current();
            $values[] = $value;
            $generator->next();
        }

        if ($values === []) {
            return null;
        }

        $chunk = new Chunk($values);

        // Only the first chunk is small. Anything that asks for a second one is
        // being consumed rather than probed, so it goes straight to the full
        // batch size instead of climbing towards it a chunk at a time.
        $thunk = new MemoizedThunk(
            static fn(): ?ChunkedSeq => self::fromGenerator($hasher, $equalizer, $generator, LazySeqConfig::CHUNK_SIZE),
        );

        return new self($hasher, $equalizer, $chunk, $thunk, $meta);
    }

    /**
     * Creates a ChunkedSeq from an array, chunking it for lazy evaluation.
     *
     * @template TValue
     *
     * @param array<int, TValue>                        $array
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return ChunkedSeq<TValue>|null
     */
    public static function fromArray(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        array $array,
        int $chunkSize = LazySeqConfig::CHUNK_SIZE,
        ?PersistentMapInterface $meta = null,
    ): ?self {
        if ($array === []) {
            return null;
        }

        $chunkValues = array_slice($array, 0, $chunkSize);
        $chunk = new Chunk($chunkValues);

        $remaining = array_slice($array, $chunkSize);

        $thunk = $remaining === []
            ? null
            : new MemoizedThunk(
                static fn(): ?ChunkedSeq => self::fromArray($hasher, $equalizer, $remaining, $chunkSize),
            );

        return new self($hasher, $equalizer, $chunk, $thunk, $meta);
    }

    public function isRealized(): bool
    {
        // ChunkedSeq is always partially realized (at least the first chunk)
        return true;
    }

    /**
     * @return T|null
     */
    public function first(): mixed
    {
        return $this->chunk->first();
    }

    /**
     * @return LazySeqInterface<T>|null
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cdr(): self|LazySeqInterface|LazySeq|null
    {
        if ($this->chunk->count() > 1) {
            return new self(
                $this->hasher,
                $this->equalizer,
                $this->chunk->drop(1),
                $this->thunk,
                $this->meta,
            );
        }

        // Need to realize the next chunk
        if (!$this->thunk instanceof MemoizedThunk) {
            return null;
        }

        // Invoke the memoized thunk (safe to call multiple times)
        $result = $this->thunk->invoke();

        if ($result instanceof LazySeqInterface) {
            return $result;
        }

        if ($result instanceof SeqInterface) {
            /** @var LazySeq<T>|null $lazy */
            $lazy = LazySeq::fromIterable(
                $this->hasher,
                $this->equalizer,
                $result->toArray(),
            );

            return $lazy;
        }

        return null;
    }

    /**
     * Mirrors Clojure's `(next s)` semantics: returns a realized `Cons`
     * holding the next head and a lazy tail, or `null` when exhausted. The
     * returned value is never a `LazySeqInterface`.
     *
     * @return Cons<mixed>|null
     */
    public function nextSeq(): ?Cons
    {
        return Cons::fromCdr($this->hasher, $this->equalizer, $this->cdr());
    }

    /**
     * @return LazySeqInterface<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function rest(): LazySeqInterface
    {
        $cdr = $this->cdr();
        if ($cdr instanceof LazySeqInterface) {
            return $cdr;
        }

        /** @var LazySeq<T> $empty */
        $empty = LazySeq::empty($this->hasher, $this->equalizer);
        return $empty;
    }

    /**
     * @param T $x
     *
     * @return self<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cons($x): self
    {
        $newValues = array_merge([$x], $this->chunk->toArray());
        $newChunk = new Chunk($newValues);

        return new self($this->hasher, $this->equalizer, $newChunk, $this->thunk, $this->meta);
    }

    public function count(): int
    {
        // Warning: This realizes the entire sequence!
        return count($this->toArray());
    }

    /**
     * @return array<int, T>
     */
    public function toArray(): array
    {
        $result = [];

        // Use the iterator which properly handles all chunks
        foreach ($this as $value) {
            $result[] = $value;
        }

        return $result;
    }

    public function getIterator(): Traversable
    {
        $current = $this;

        // Iteratively process chunks to avoid deep recursion. `$current` only
        // ever advances to another `self`; every other tail shape breaks below.
        while (true) {
            foreach ($current->chunk->toArray() as $value) {
                yield $value;
            }

            // Move to next chunk
            if (!$current->thunk instanceof MemoizedThunk) {
                break;
            }

            // Invoke the memoized thunk (safe to call multiple times)
            $rest = $current->thunk->invoke();

            if ($rest instanceof self) {
                $current = $rest;
            } elseif ($rest !== null && is_iterable($rest)) {
                foreach ($rest as $value) {
                    yield $value;
                }

                break;
            } else {
                break;
            }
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
        return new self($this->hasher, $this->equalizer, $this->chunk, $this->thunk, $meta);
    }

    public function hash(): int
    {
        // Realize and hash the sequence (similar to LazySeq). Delegating to
        // orderedHash keeps the 32-bit accumulator wrap that prevents the int
        // overflow fixed in #2585 — the bare `31 * $hash` loop here did not.
        return $this->hasher->orderedHash($this);
    }

    public function equals(mixed $other): bool
    {
        // Short-circuit on identity — avoids realizing infinite lazy-seqs when comparing against self.
        if ($this === $other) {
            return true;
        }

        $otherIter = LazySeqEquality::iteratorFor($other);
        if (!$otherIter instanceof Generator) {
            return false;
        }

        return LazySeqEquality::walkPairwise($this->getIterator(), $otherIter, $this->equalizer);
    }
}

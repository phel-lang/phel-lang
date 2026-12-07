<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Countable;
use Generator;
use IteratorAggregate;
use LogicException;
use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use Phel\Lang\SeqInterface;
use RuntimeException;

use Throwable;
use Traversable;

use function array_slice;
use function count;
use function intdiv;
use function is_string;
use function sprintf;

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
    /** @var Chunk<mixed>|null */
    private static ?Chunk $emptyChunk = null;

    /**
     * Set while a seq built by {@see self::fromGenerator()} has not pulled its
     * first chunk: the generator, or the anchor that holds it, or for a
     * `withMeta` copy the seq that holds it, so the generator is read once.
     * `true` while that pull runs. If the pull threw, a text naming the error,
     * for the `RuntimeException` every later read throws: the error itself
     * would tie the seq to its trace.
     *
     * @var ChunkedSeq<T>|Generator<int, T>|GeneratorReleaseAnchor|string|true|null
     */
    private Generator|self|GeneratorReleaseAnchor|string|true|null $pending = null;

    private int $pendingChunkSize = 0;

    /**
     * @param Chunk<T>                                  $chunk The current chunk of realized values
     * @param MemoizedThunk|null                        $thunk A memoized thunk that produces the rest of the sequence
     * @param PersistentMapInterface<mixed, mixed>|null $meta  Metadata for this sequence
     */
    public function __construct(
        private readonly HasherInterface $hasher,
        private readonly EqualizerInterface $equalizer,
        private Chunk $chunk,
        private ?MemoizedThunk $thunk,
        private readonly ?PersistentMapInterface $meta = null,
    ) {}

    /**
     * @internal called by PHP when cloning the sequence
     */
    public function __clone()
    {
        if ($this->pending instanceof GeneratorReleaseAnchor) {
            $this->pending = clone $this->pending;
        }
    }

    /**
     * Creates a ChunkedSeq from a Generator, realizing elements in chunks.
     * Nothing is pulled until the seq is first read, as in Clojure; an empty
     * generator gives an empty seq.
     *
     * @template TValue
     *
     * @param Generator<int, TValue>                    $generator
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return ChunkedSeq<TValue>
     */
    public static function fromGenerator(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        Generator $generator,
        int $chunkSize = LazySeqConfig::FIRST_CHUNK_SIZE,
        ?PersistentMapInterface $meta = null,
    ): self {
        /** @var Chunk<TValue> $empty an empty chunk holds no value of any type */
        $empty = self::$emptyChunk ??= new Chunk([]);
        $seq = new self($hasher, $equalizer, $empty, null, $meta);
        $seq->pending = $generator;
        $seq->pendingChunkSize = $chunkSize;
        if (--GeneratorReleaseAnchor::$untilAnchor === 0) {
            $seq->pending = GeneratorReleaseAnchor::hold($generator);
        }

        return $seq;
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

        if ($chunkSize < 1) {
            return self::fromArrayRest($hasher, $equalizer, $array, $chunkSize, $meta);
        }

        $blockSize = $chunkSize >= LazySeqConfig::CHUNK_SIZE ? $chunkSize : $chunkSize * intdiv(LazySeqConfig::CHUNK_SIZE, $chunkSize);

        return self::fromBlock($hasher, $equalizer, ArrayBlock::of($array, $blockSize), $chunkSize, $meta);
    }

    public function isRealized(): bool
    {
        $pending = $this->pending;

        return $pending === null || ($pending instanceof self && $pending->isRealized());
    }

    /**
     * The values this seq holds and what follows them, or null while its first
     * chunk is not pulled. What follows is `false` when reaching it would run
     * the generator. Realizes nothing.
     *
     * @internal printers read it to show a seq without running its generator
     *
     * @return array{array<int, T>, mixed}|null
     */
    public function realizedStep(): ?array
    {
        $pending = $this->pending;
        if ($pending instanceof self) {
            return $pending->realizedStep();
        }

        if ($pending !== null) {
            return null;
        }

        $thunk = $this->thunk;
        if (!$thunk instanceof MemoizedThunk) {
            return [$this->chunk->toArray(), null];
        }

        return [$this->chunk->toArray(), $thunk->isRealized() ? $thunk->invoke() : false];
    }

    /**
     * @return T|null
     */
    public function first(): mixed
    {
        $first = $this->chunk->first();
        if ($first !== null || $this->pending === null) {
            return $first;
        }

        // A pending seq holds an empty chunk, so only a nil head gets here.
        $this->start();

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
            );
        }

        if ($this->pending !== null) {
            $this->start();

            return $this->cdr();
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
     * Like Clojure's `(cons x seq)`: one cell whose tail is this seq, metadata
     * included, with nothing realized.
     *
     * @param T $x
     *
     * @return Cons<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cons($x): Cons
    {
        return new Cons($this->hasher, $this->equalizer, $x, $this);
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
        if ($this->pending !== null) {
            $this->start();
        }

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
        $seq = new self($this->hasher, $this->equalizer, $this->chunk, $this->thunk, $meta);
        $pending = $this->pending;
        if ($pending !== null) {
            // Point at the seq that holds the generator, never at another copy:
            // copies of copies would chain, and freeing the last of a long
            // chain recursed once per link.
            $seq->pending = $pending instanceof self ? $pending : $this;
        }

        return $seq;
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
        return SequentialEquality::equals($this, $other, $this->equalizer);
    }

    /**
     * @template TValue
     *
     * @param ArrayBlock<TValue>                        $block
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return ChunkedSeq<TValue>
     */
    private static function fromBlock(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        ArrayBlock $block,
        int $chunkSize,
        ?PersistentMapInterface $meta = null,
    ): self {
        $items = count($block->items) <= $chunkSize ? $block->items : array_slice($block->items, 0, $chunkSize);
        $nextBlock = $block->drop($chunkSize);

        $thunk = $nextBlock instanceof ArrayBlock
            ? new MemoizedThunk(
                static fn(): ChunkedSeq => self::fromBlock($hasher, $equalizer, $nextBlock, $chunkSize),
            )
            : null;

        return new self($hasher, $equalizer, new Chunk($items), $thunk, $meta);
    }

    /**
     * A chunk size below 1 never reaches the end of the array; this keeps that as it was.
     *
     * @template TValue
     *
     * @param array<int, TValue>                        $array
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return ChunkedSeq<TValue>|null
     */
    private static function fromArrayRest(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        array $array,
        int $chunkSize,
        ?PersistentMapInterface $meta = null,
    ): ?self {
        if ($array === []) {
            return null;
        }

        $remaining = array_slice($array, $chunkSize);
        $thunk = $remaining === []
            ? null
            : new MemoizedThunk(
                static fn(): ?ChunkedSeq => self::fromArrayRest($hasher, $equalizer, $remaining, $chunkSize),
            );

        return new self($hasher, $equalizer, new Chunk(array_slice($array, 0, $chunkSize)), $thunk, $meta);
    }

    /**
     * @template TValue
     *
     * @param Generator<int, TValue> $generator
     *
     * @return ChunkedSeq<TValue>|null
     */
    private static function pullChunk(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        Generator $generator,
        int $chunkSize,
    ): ?self {
        $values = self::pull($generator, $chunkSize);
        if ($values === []) {
            return null;
        }

        return new self($hasher, $equalizer, new Chunk($values), self::restOf($hasher, $equalizer, $generator));
    }

    /**
     * @template TValue
     *
     * @param Generator<int, TValue> $generator
     *
     * @return list<TValue>
     */
    private static function pull(Generator $generator, int $chunkSize): array
    {
        $values = [];

        while ($generator->valid() && count($values) < $chunkSize) {
            /** @var TValue $value valid() was checked, so this is a yielded value. */
            $value = $generator->current();
            $values[] = $value;
            $generator->next();
        }

        return $values;
    }

    /**
     * Only the first chunk is small. Anything that asks for a second one is
     * being consumed rather than probed, so it goes straight to the full
     * batch size instead of climbing towards it a chunk at a time.
     *
     * @param Generator<int, mixed> $generator
     */
    private static function restOf(HasherInterface $hasher, EqualizerInterface $equalizer, Generator $generator): MemoizedThunk
    {
        return new MemoizedThunk(
            static fn(): ?ChunkedSeq => self::pullChunk($hasher, $equalizer, $generator, LazySeqConfig::CHUNK_SIZE),
        );
    }

    private function start(): void
    {
        $pending = $this->pending;
        if ($pending instanceof Generator) {
            $this->pending = true;
            try {
                // Inlined `pull()` and `restOf()`: this runs once per generator
                // seq, and the two calls measured on short seqs.
                $values = [];
                $chunkSize = $this->pendingChunkSize;
                while ($pending->valid() && count($values) < $chunkSize) {
                    /** @var T $value valid() was checked, so this is a yielded value. */
                    $value = $pending->current();
                    $values[] = $value;
                    $pending->next();
                }
            } catch (Throwable $throwable) {
                $this->pending = sprintf('A generator-backed seq failed on an earlier read with %s: %s', $throwable::class, $throwable->getMessage());

                throw $throwable;
            }

            $this->pending = null;
            if ($values !== []) {
                $this->chunk = new Chunk($values);
                $hasher = $this->hasher;
                $equalizer = $this->equalizer;
                $this->thunk = new MemoizedThunk(
                    static fn(): ?ChunkedSeq => self::pullChunk($hasher, $equalizer, $pending, LazySeqConfig::CHUNK_SIZE),
                );
            }

            return;
        }

        if ($pending instanceof self) {
            if ($pending->pending !== null) {
                $pending->start();
            }

            $this->pending = null;
            $this->chunk = $pending->chunk;
            $this->thunk = $pending->thunk;

            return;
        }

        if ($pending instanceof GeneratorReleaseAnchor) {
            /** @var Generator<int, T> $generator the anchor holds the generator this seq was built from */
            $generator = $pending->disarm();
            $this->pending = $generator;
            $this->start();

            return;
        }

        if (is_string($pending)) {
            throw new RuntimeException($pending);
        }

        throw new LogicException('A generator-backed seq was read while its own first chunk was being pulled.');
    }
}

<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Countable;
use Fiber;
use Generator;
use IteratorAggregate;
use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Exceptions\NotASeqException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use Phel\Lang\Seq;

use Phel\Lang\SeqInterface;

use Throwable;
use Traversable;

use function array_pop;
use function count;
use function gc_status;
use function is_array;
use function is_object;
use function register_shutdown_function;
use function spl_object_id;

/**
 * A lazy sequence that defers computation until values are actually needed.
 * Once realized, values are cached for subsequent access.
 *
 * @template T
 *
 * @implements LazySeqInterface<T>
 * @implements IteratorAggregate<int, T>
 *
 * @extends AbstractType<LazySeqInterface<T>>
 */
final class LazySeq extends AbstractType implements LazySeqInterface, Countable, IteratorAggregate
{
    /** @var (callable(): mixed)|null The thunk that produces the sequence (null once realized) */
    private $fn;

    /**
     * Whatever the thunk returned (null until computed). Deliberately as wide
     * as the thunk itself: `(lazy-seq 5)` stores a raw `int` here, and
     * {@see self::realizeSeq()} is the single place that narrows it to a seq.
     */
    private mixed $realized = null;

    /**
     * Links handed over by destructors that ran while a release was already
     * draining, waiting to be dropped by that drain. See {@see self::__destruct()}.
     *
     * @var list<object>
     */
    private static array $graveyard = [];

    /**
     * Who drains {@see self::$graveyard}: `false` when no release is running,
     * `true` for the main stack, else the object id of the fiber it runs in.
     * An id, not the fiber: holding the fiber would keep one that is dropped
     * while suspended mid-drain from being destroyed and unwinding.
     */
    private static int|bool $burying = false;

    /** Destructor calls so far; every 32nd one cuts the engine's recursion. */
    private static int $released = 0;

    /** Whether {@see self::hookShutdown()} has run. */
    private static bool $hooked = false;

    /**
     * Set by a shutdown function, so before PHP's destructor pass over live
     * objects, which must not empty them.
     */
    private static bool $shuttingDown = false;

    /**
     * @param callable(): mixed                         $fn   A thunk (nullary function) that returns a sequence or null
     * @param PersistentMapInterface<mixed, mixed>|null $meta Metadata for this sequence
     */
    public function __construct(
        private readonly HasherInterface $hasher,
        private readonly EqualizerInterface $equalizer,
        callable $fn,
        private ?PersistentMapInterface $meta = null,
    ) {
        $this->fn = $fn;
        if (!self::$hooked) {
            self::hookShutdown();
        }
    }

    /**
     * Releases the rest of the chain without deep recursion.
     *
     * PHP frees an object's properties as part of freeing the object, with no
     * stack guard, so dropping the head of a walked `LazySeq -> Cons -> LazySeq`
     * chain recursed once per cell and segfaulted past tens of thousands of
     * cells (fewer inside a fiber, whose stack is smaller). The engine still
     * frees most links, but every 32nd call moves the link into a queue: the
     * outermost such destructor drops the queued links one at a time in a
     * loop, and each cut further down queues its own link, so the stack never
     * holds more than 32 links. A link someone else still holds, such as a
     * shared tail, is not freed by the drop.
     *
     * Keep this inline, without helper calls: it runs once per freed link. A
     * drain is per fiber, as each fiber has its own stack: a generator
     * `finally` that suspends the fiber mid-drain leaves releases elsewhere to
     * drain on their own stack.
     *
     * Limits:
     * - Only the first exception from a nested destructor is rethrown, once
     *   the queue is empty; later ones are dropped.
     * - Links released while a drain runs wait for it, so user code that
     *   streams a long seq inside a value's destructor or a generator
     *   `finally` holds what it streamed until the drain moves on.
     * - Links queued by a fiber that is dropped while suspended mid-drain wait
     *   for the next drain.
     * - When the object may survive (PHP's destructor pass after shutdown
     *   functions, or a cycle collection), nothing is detached, so a long
     *   chain freed there recurses as it did before.
     *
     * @internal called by the engine; not part of the public API
     */
    public function __destruct()
    {
        // Most calls return here and let the engine free the link itself.
        // Every 32nd call cuts the recursion, so it never runs deeper than 32
        // links.
        if ((++self::$released & 31) !== 0) {
            return;
        }

        $child = $this->realized ?? $this->fn;
        if (!is_object($child)) {
            return;
        }

        $owner = self::$burying;
        if ($owner === true || ($owner !== false && ($fiber = Fiber::getCurrent()) instanceof Fiber && $owner === spl_object_id($fiber))) {
            self::$graveyard[] = $child;

            return;
        }

        // Detaching empties this object, which is only safe when it is really
        // being freed. PHP also calls destructors on objects that survive: on
        // every live object once shutdown functions have run, and on cycle
        // members during collection, which a destructor can resurrect.
        if (self::$shuttingDown || gc_status()['running']) {
            return;
        }

        $fiber = Fiber::getCurrent();
        self::$burying = $fiber instanceof Fiber ? spl_object_id($fiber) : true;
        // This frame can be suspended mid-drain; holding the fiber here would
        // keep a dropped fiber alive until the cycle collector runs.
        unset($fiber);
        // Detach first: once this returns, the engine would free these
        // properties itself and recurse into them.
        $this->realized = null;
        $this->fn = null;
        $error = null;
        try {
            // Dropping `$child` frees it, and its own link lands in the queue.
            // A throwing destructor restarts the inner loop, which goes on
            // with the queue as it stands.
            while (true) {
                try {
                    while (true) {
                        $child = null;
                        if (self::$graveyard === []) {
                            break 2;
                        }

                        $child = array_pop(self::$graveyard);
                    }
                } catch (Throwable $throwable) {
                    $error ??= $throwable;
                }
            }
        } finally {
            // Never back to an earlier owner: drains in two fibers can end in
            // either order, and a stale owner would queue links nobody drains.
            // A drain resumed after this nests one level per link, still flat.
            self::$burying = false;
        }

        if ($error instanceof Throwable) {
            throw $error;
        }
    }

    /**
     * @template TValue
     *
     * @param Generator<mixed, TValue>                  $generator
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return self<TValue>
     */
    public static function fromGenerator(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        Generator $generator,
        ?PersistentMapInterface $meta = null,
    ): self {
        /** @var self<TValue> $result */
        $result = new self(
            $hasher,
            $equalizer,
            // One `Cons` over a fresh lazy tail, not `new self(...)->cons(...)`.
            // `cons()` wraps its result in another `LazySeq` holding another
            // thunk, so that spelling allocated two `LazySeq`s and two closures
            // per element and put a second thunk call between the caller and
            // the value. Building the tail does not pull from the generator, so
            // it is still lazy. Realizing 64 elements of a `concat` went from
            // 95.9μs to 61.4μs. Built inline rather than through `tailOf()`:
            // `map` and `filter` return this unrealized, and the extra call
            // frame measured at 7% to 11% on that path.
            static function () use ($generator, $hasher, $equalizer): ?SeqInterface {
                if (!$generator->valid()) {
                    return null;
                }

                /** @var TValue $value valid() was checked, so this is a yielded value. */
                $value = $generator->current();

                return new Cons($hasher, $equalizer, $value, self::tailOf($hasher, $equalizer, $generator));
            },
            $meta,
        );

        return $result;
    }

    /**
     * Creates a LazySeq from any PHP Traversable (Iterator, Generator,
     * IteratorAggregate, ...), pulling one element at a time.
     *
     * Unlike {@see fromIterable}, a non-array, non-Generator Traversable is
     * NOT materialised eagerly, so a large or infinite cursor (DB result,
     * stream reader, paginated API) streams lazily.
     *
     * @template TValue
     *
     * @param Traversable<mixed, TValue>                $traversable
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return self<TValue>
     */
    public static function fromTraversable(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        Traversable $traversable,
        ?PersistentMapInterface $meta = null,
    ): self {
        /** @var Generator<mixed, TValue> $generator */
        $generator = $traversable instanceof Generator
            ? $traversable
            : (static function () use ($traversable): Generator {
                yield from $traversable;
            })();

        return self::fromGenerator($hasher, $equalizer, $generator, $meta);
    }

    /**
     * @template TValue
     *
     * @param iterable<TValue>                          $iterable
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return self<TValue>|null
     */
    public static function fromIterable(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        iterable $iterable,
        ?PersistentMapInterface $meta = null,
    ): ?self {
        if (is_array($iterable)) {
            /** @var self<TValue>|null $result */
            $result = self::fromArray($hasher, $equalizer, $iterable, $meta);

            return $result;
        }

        if ($iterable instanceof Generator) {
            /** @var Generator<mixed, TValue> $generator */
            $generator = $iterable;
            /** @var self<TValue> $result */
            $result = self::fromGenerator($hasher, $equalizer, $generator, $meta);

            return $result;
        }

        $array = [];
        foreach ($iterable as $item) {
            $array[] = $item;
        }

        /** @var self<TValue>|null $result */
        $result = self::fromArray($hasher, $equalizer, $array, $meta);

        return $result;
    }

    /**
     * @template TValue
     *
     * @param array<int, TValue>                        $array
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return self<TValue>|null
     */
    public static function fromArray(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        array $array,
        ?PersistentMapInterface $meta = null,
    ): ?self {
        if ($array === []) {
            return null;
        }

        $first = array_shift($array);

        /** @var self<TValue> $result */
        $result = new self(
            $hasher,
            $equalizer,
            static fn(): ?LazySeq => self::fromArray($hasher, $equalizer, $array),
            $meta,
        )->cons($first);

        return $result;
    }

    /**
     * Returns a realized empty `LazySeq` whose thunk yields `null`. Used
     * as a sentinel tail when no further elements remain.
     *
     * @return self<T>
     */
    public static function empty(HasherInterface $hasher, EqualizerInterface $equalizer): self
    {
        /** @var self<T> $empty */
        $empty = new self($hasher, $equalizer, static fn(): null => null);
        return $empty;
    }

    public function isRealized(): bool
    {
        return $this->fn === null;
    }

    /**
     * @return T|null
     */
    public function first()
    {
        $seq = $this->realizeSeq();

        if (!$seq instanceof SeqInterface) {
            return null;
        }

        return $seq->first();
    }

    /**
     * Returns the tail seq without forcing the head of that tail. Callers
     * who need to know whether the tail is empty must probe with `first()`
     * or use `nextSeq()`.
     *
     * @return LazySeqInterface<T>|null
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cdr(): LazySeqInterface|self|null
    {
        $seq = $this->realizeSeq();

        if (!$seq instanceof SeqInterface) {
            return null;
        }

        $rest = $seq->cdr();

        if ($rest === null) {
            return null;
        }

        if ($rest instanceof LazySeqInterface) {
            return $rest;
        }

        /** @var self<T> $result */
        $result = new self($this->hasher, $this->equalizer, static fn(): SeqInterface => $rest);

        return $result;
    }

    /**
     * Mirrors Clojure's `(next s)` semantics: returns a realized cons cell
     * (`Cons`) holding the next head and a lazy tail, or `null` when
     * the tail is exhausted. The returned value is never a
     * `LazySeqInterface`.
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
    public function rest(): self|LazySeqInterface
    {
        return $this->cdr() ?? self::empty($this->hasher, $this->equalizer);
    }

    /**
     * @param T $x
     *
     * @return self<T>
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function cons($x): self
    {
        $hasher = $this->hasher;
        $equalizer = $this->equalizer;
        $self = $this;

        /** @var self<T> $result */
        $result = new self(
            $hasher,
            $equalizer,
            static fn(): Cons => new Cons($hasher, $equalizer, $x, $self),
            $this->meta,
        );

        return $result;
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
        $seq = $this;

        // `$seq` only ever advances to another `self` (every other tail shape
        // breaks below), so the walk is bounded by the breaks, not by a guard.
        while (true) {
            // `realize() === null` is the only reliable "empty" signal;
            // `first() === null` is ambiguous because the user may have
            // stored `nil` as a legitimate value. Empty `Countable`
            // collections (e.g. `(lazy-seq [])`) also count as empty.
            $realized = $seq->realizeSeq();
            if (!$realized instanceof SeqInterface) {
                break;
            }

            if ($this->isEmptySeq($realized)) {
                break;
            }

            $result[] = $realized->first();

            $next = $seq->cdr();
            if (!$next instanceof LazySeqInterface) {
                break;
            }

            // Handle both LazySeq and other SeqInterface implementations
            if ($next instanceof self) {
                $seq = $next;
            } else {
                // Realize remaining non-lazy sequence
                $remaining = $next->toArray();
                $result = array_merge($result, $remaining);
                break;
            }
        }

        return $result;
    }

    /**
     * @return Traversable<int, T>
     */
    public function getIterator(): Traversable
    {
        $seq = $this;

        // `$seq` only ever advances to another `self`; every other tail shape
        // returns below, so the walk has no condition of its own.
        while (true) {
            // See `toArray()`: realize is the only nil-safe empty check.
            $realized = $seq->realizeSeq();
            if (!$realized instanceof SeqInterface) {
                return;
            }

            if ($this->isEmptySeq($realized)) {
                return;
            }

            yield $realized->first();

            $next = $seq->cdr();
            if (!$next instanceof LazySeqInterface) {
                return;
            }

            if (!$next instanceof self) {
                // A lazy tail that is not a `LazySeq` (today: `ChunkedSeq`,
                // which everything built on `lazy-seq-from-generator` returns)
                // cannot drive this loop, which walks `LazySeq` links. Hand off
                // to its own iterator, itself a generator, so this stays lazy.
                // Ending the walk here instead silently dropped the rest while
                // `count` still reported the full length (#3020); `toArray()`
                // merges the same tail, and the two must not disagree.
                //
                // Yield each value rather than `yield from`: that keeps the
                // keys contiguous with the ones yielded above, which a caller
                // using `iterator_to_array()` with preserved keys relies on.
                foreach ($next as $value) {
                    yield $value;
                }

                return;
            }

            $seq = $next;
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
        if ($this->fn === null) {
            $clone = clone $this;
            $clone->meta = $meta;

            return $clone;
        }

        // An unrealized copy reads through the original, so the thunk runs once
        // and a generator it closes over is consumed by one owner only.
        $source = $this;

        /** @var static $copy */
        $copy = new self($this->hasher, $this->equalizer, static fn(): mixed => $source->realize(), $meta);

        return $copy;
    }

    public function hash(): int
    {
        // Realize and hash the sequence (similar to PersistentList)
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

    private static function hookShutdown(): void
    {
        self::$hooked = true;
        register_shutdown_function(static function (): void {
            self::$shuttingDown = true;
        });
    }

    /**
     * The rest of a {@see self::fromGenerator()} seq after the element the
     * generator is on.
     *
     * The tail advances the generator when it is realized, not when the head
     * is: `next()` resumes the generator body, which for `map` or `filter` runs
     * user code on the following element. Advancing right after reading the
     * head made `(take 2 (map f xs))` call `f` three times (#4007).
     *
     * @template TValue
     *
     * @param Generator<mixed, TValue> $generator
     *
     * @return self<TValue>
     */
    private static function tailOf(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        Generator $generator,
    ): self {
        /** @var self<TValue> $result */
        $result = new self(
            $hasher,
            $equalizer,
            static function () use ($generator, $hasher, $equalizer): ?SeqInterface {
                $generator->next();
                if (!$generator->valid()) {
                    return null;
                }

                /** @var TValue $value valid() was checked, so this is a yielded value. */
                $value = $generator->current();

                return new Cons($hasher, $equalizer, $value, self::tailOf($hasher, $equalizer, $generator));
            },
        );

        return $result;
    }

    /**
     * Whether a realized seq holds no elements, without realizing it.
     *
     * `count()` cannot answer this for a lazy seq: both `LazySeq::count()` and
     * `ChunkedSeq::count()` compute it by realizing the whole sequence, and
     * each says so in its own comment. Asking it here materialized every
     * element of a chunked tail before the first one was yielded, and over an
     * unbounded source never returned at all (#3023).
     *
     * `first() === null` cannot answer it either, because nil is a legitimate
     * element: `(lazy-seq [nil])` holds one, not zero.
     *
     * So: a Countable that is not lazy knows its size in O(1) and is asked
     * directly, and a lazy one is probed with {@see Seq::isEmpty()}, which
     * pulls at most one element and therefore distinguishes "empty" from
     * "first element is nil" without draining anything.
     */
    private function isEmptySeq(mixed $seq): bool
    {
        // A `Cons` carries a mandatory `first`, so it is non-empty by
        // construction. Without this it falls to `Seq::isEmpty()` below, which
        // answers the same question by building a generator and advancing it
        // once, per element of every realized lazy seq.
        if ($seq instanceof Cons) {
            return false;
        }

        if ($seq instanceof Countable && !$seq instanceof LazySeqInterface) {
            return count($seq) === 0;
        }

        if ($seq instanceof Traversable) {
            return Seq::isEmpty($seq);
        }

        return false;
    }

    /**
     * Realizes this lazy sequence and narrows the result to a seq.
     *
     * A thunk may hand back anything at all, since `(lazy-seq <body>)` splices
     * the user's body verbatim, so the narrowing lives here rather than in the
     * property type.
     *
     * @throws NotASeqException when the body produced a non-seq value
     *
     * @return SeqInterface<mixed, SeqInterface<mixed, LazySeqInterface<mixed>>>|null
     */
    private function realizeSeq(): ?SeqInterface
    {
        $realized = $this->realize();

        if ($realized === null || $realized instanceof SeqInterface) {
            /** @var SeqInterface<mixed, SeqInterface<mixed, LazySeqInterface<mixed>>>|null $realized */
            return $realized;
        }

        throw NotASeqException::forValue($realized);
    }

    /**
     * Realizes this lazy sequence if not already realized, caching whatever the
     * thunk produced. Uses an iterative approach to avoid stack overflow.
     *
     * The raw value is cached even when it is not a seq, so that repeated
     * access keeps reporting the same failure instead of turning into an empty
     * sequence after the first call.
     */
    private function realize(): mixed
    {
        if ($this->fn === null) {
            return $this->realized;
        }

        $fn = $this->fn;
        $this->fn = null; // Clear the function to allow garbage collection

        $result = $fn();

        // Iteratively realize nested LazySeqs to avoid recursion. Each nested
        // seq whose thunk is taken here gets the final result too, so another
        // holder of it does not read it as empty.
        $stolen = [];
        while ($result instanceof self && $result->fn !== null) {
            $nestedFn = $result->fn;
            $result->fn = null;
            $stolen[] = $result;
            $result = $nestedFn();
        }

        foreach ($stolen as $nested) {
            $nested->realized = $result;
        }

        $this->realized = $result;

        return $result;
    }
}

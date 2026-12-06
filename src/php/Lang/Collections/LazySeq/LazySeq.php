<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use ArrayObject;
use Closure;
use Countable;
use Exception;
use Fiber;
use Generator;
use IteratorAggregate;
use LogicException;
use NoDiscard;
use Phel\Lang\AbstractType;
use Phel\Lang\Collections\Exceptions\NotASeqException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\ReleaseErrors;
use Phel\Lang\Collections\SequentialEquality;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use Phel\Lang\Seq;
use Phel\Lang\SeqInterface;
use RuntimeException;
use Throwable;
use Traversable;

use function array_pop;
use function count;
use function gc_status;
use function is_array;
use function is_object;
use function register_shutdown_function;
use function spl_object_id;
use function sprintf;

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
    private const string SELF_READ = 'A lazy seq was read while its own body was being realized.';

    private const string INTERRUPTED = 'A generator-backed seq was read after an earlier read of it was interrupted, so its generator cannot run again.';

    /**
     * The thunk that produces the sequence: null once realized, and the cell
     * itself while its thunk runs, so a read from inside that run throws.
     *
     * @var (callable(): mixed)|self<T>|null
     */
    private $fn;

    /**
     * Whatever the thunk returned (null until computed). Deliberately as wide
     * as the thunk itself: `(lazy-seq 5)` stores a raw `int` here, and
     * {@see self::realizeSeq()} is the single place that narrows it to a seq.
     */
    private mixed $realized = null;

    /** Built by {@see self::fromCons()}: its metadata is the cell's. */
    private bool $wrapsCell = false;

    private static ?Closure $noThunk = null;

    /** The error a generator thunk is throwing, so its cell fails for good instead of retrying. */
    private static ?Throwable $generatorError = null;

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

    /** State of the pseudo-random draw that picks which calls cut. */
    private static int $released = 0;

    /**
     * Bits of the draw that must all be zero for a call to cut: five bits, so
     * one call in 32. Zero once shutting down, so every call cuts.
     */
    private static int $cutMask = 0x1F0000;

    /** Whether the shutdown hook is registered. */
    private static bool $hooked = false;

    /**
     * False until the shutdown hook is registered, and again when links wait
     * in the queue outside a drain: kept during shutdown, or left by a fiber
     * dropped mid-drain. The constructor checks only this.
     */
    private static bool $settled = false;

    /**
     * Set by a shutdown function, so before PHP's destructor pass over live
     * objects, which must not empty them.
     */
    private static bool $shuttingDown = false;

    /** Set once the last shutdown function ran: the destructor pass is next. */
    private static bool $destructorPass = false;

    /** Whether a link was kept since {@see self::markDestructorPass()} last ran. */
    private static bool $releasedSinceMark = false;

    /** An error from a drain that a constructor ran, for the next release to throw. */
    private static ?Throwable $deferredError = null;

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
        if (!self::$settled) {
            $this->settle();
        }
    }

    /**
     * Releases the rest of the chain without deep recursion.
     *
     * PHP frees an object's properties as part of freeing the object, with no
     * stack guard, so dropping the head of a walked `LazySeq -> Cons -> LazySeq`
     * chain recursed once per cell and segfaulted past tens of thousands of
     * cells (fewer inside a fiber, whose stack is smaller). The engine still
     * frees most links, but about one call in 32 moves the link into a queue:
     * the outermost such destructor drops the queued links one at a time in a
     * loop, and each cut further down queues its own link, so the recursion
     * stays shallow. A link someone else still holds, such as a
     * shared tail, is not freed by the drop.
     *
     * Keep this inline, without helper calls: it runs once per freed link. A
     * drain is per fiber, as each fiber has its own stack: a generator
     * `finally` that suspends the fiber mid-drain leaves releases elsewhere to
     * drain on their own stack.
     *
     * Limits:
     * - Errors from nested destructors are rethrown once the queue is empty:
     *   the first one, with each later one at the end of its previous chain
     *   ({@see ReleaseErrors::chain()}). An error from a drain a constructor
     *   ran waits for the next release that drains, possibly an unrelated
     *   one, and is lost if the process ends first.
     * - Links released while a drain runs wait for it, so user code that
     *   streams a long seq inside a value's destructor or a generator
     *   `finally` holds what it streamed until the drain moves on.
     * - Links queued by a fiber that is dropped while suspended mid-drain
     *   wait for the next drain or the next seq built.
     * - Once shutdown functions start, every call keeps its link in the queue
     *   instead of detaching, as PHP's destructor pass calls destructors on
     *   objects still in use. The kept links wait for the next seq built, so
     *   a long seq released last in a shutdown function holds its memory
     *   until the process ends. Releases there cost more: about 700ns per
     *   seq built and dropped against 300ns, and 1,130ns per streamed
     *   element against 715ns. That matters only for an app whose main loop
     *   runs in a shutdown function.
     * - A shutdown function registered before the first seq that calls
     *   `exit()` skips the hook, so the destructor pass can empty seqs still
     *   in use. One that calls `exit()` later skips only the mark of the
     *   destructor pass, so a seq built there can drain links that recurse.
     * - A cycle collection cuts nothing, as a destructor can resurrect what
     *   it collects, so a long chain freed as part of a cycle recurses as it
     *   did before. Keeping its links instead only delays the collection: the
     *   collector frees what it already destructed recursively.
     *
     * @internal called by the engine; not part of the public API
     */
    public function __destruct()
    {
        // Most calls return here and let the engine free the link itself. A
        // pseudo-random one in 32 cuts the recursion. Not every 32nd: a fixed
        // period can lock onto a regular shape, such as a seq whose elements
        // are seqs, and never cut the spine. This full-period generator never
        // goes more than 364 calls of one class without a cut, from any state.
        // A cut that lands on an element does not cut the spine, so the
        // spine's longest uncut run grows with the calls per element: 403
        // links with one, at most 3,850 (at 768 calls per link) over a full
        // scan. A fiber with the default stack crashed at 15,000 links, about
        // 2.6 times that; a smaller `fiber.stack_size` leaves less. A nesting
        // depth count cannot see the engine's recursion: it frees the
        // properties after this returns.
        if (((self::$released = (self::$released * 1103515245 + 12345) & 0x7FFFFFFF) & self::$cutMask) !== 0) {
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
        if (self::$shuttingDown) {
            // Kept, not detached: holding the link stops the engine recursing
            // into it, and nothing is emptied. Until the destructor pass, the
            // next seq built drops it, so a seq streamed in a shutdown function
            // is still freed as it goes.
            self::$graveyard[] = $child;
            self::$settled = false;
            self::$releasedSinceMark = true;
            $error = self::$deferredError;
            if ($error instanceof Throwable) {
                self::$deferredError = null;

                throw $error;
            }

            return;
        }

        // Keeping the link would resurrect garbage until a later drain and a
        // second collection, and the collector frees it recursively anyway.
        if (gc_status()['running']) {
            return;
        }

        self::$graveyard[] = $child;
        unset($child);
        // Detach first: once this returns, the engine would free these
        // properties itself and recurse into them.
        $this->realized = null;
        $this->fn = null;
        $error = $this->drain();
        if (self::$deferredError instanceof Throwable) {
            $error = $error instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : self::$deferredError;
            self::$deferredError = null;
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
                try {
                    if (!$generator->valid()) {
                        return self::endOf($generator);
                    }
                } catch (Throwable $throwable) {
                    self::$generatorError = $throwable;

                    throw $throwable;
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

        $list = array_values($array);

        /** @var self<TValue> $result */
        $result = self::fromSlotsAt($hasher, $equalizer, new ArrayObject($list), count($list), 0, $meta);

        return $result;
    }

    /**
     * A `LazySeq` already realized to `$cell`, holding no thunk: a closure
     * that captures the cell costs more memory than the cell itself. It takes
     * the cell's metadata, so `rest` of a `cons` onto the cell reads as the
     * cell, as in Clojure, and `next` returns the cell itself.
     *
     * @internal only `Cons::cons()` builds one
     *
     * @template TValue
     *
     * @param Cons<TValue> $cell
     *
     * @return self<TValue>
     */
    public static function fromCons(HasherInterface $hasher, EqualizerInterface $equalizer, Cons $cell): self
    {
        /** @var self<TValue> $lazy */
        $lazy = new self($hasher, $equalizer, self::$noThunk ??= static fn(): null => null, $cell->getMeta());
        $lazy->fn = null;
        $lazy->realized = $cell;
        $lazy->wrapsCell = true;

        return $lazy;
    }

    /**
     * The `Cons` cell this seq is realized to, directly or through one
     * {@see self::fromCons()} wrapper, or `null` when it is not realized yet
     * or realized to another seq. Realizes nothing.
     *
     * @internal only `Cons::fromCdr()` reads it, so `next` hands back that cell
     *
     * @return Cons<T>|null
     */
    public function realizedCell(): ?Cons
    {
        if ($this->fn !== null) {
            return null;
        }

        $cell = $this->realized;
        if ($cell instanceof self && $cell->wrapsCell) {
            $cell = $cell->realized;
        }

        if (!$cell instanceof Cons) {
            return null;
        }

        /** @var Cons<T> $cell */

        return $cell;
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
     * Whatever the thunk returned, once {@see self::isRealized()} is true.
     * Realizes nothing.
     *
     * @internal printers read it to show a seq without running its body
     */
    public function realizedValue(): mixed
    {
        return $this->fn === null ? $this->realized : null;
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
            // `next` hands back the wrapped cell, so the new metadata goes on a copy of it.
            if ($this->wrapsCell && $this->realized instanceof Cons) {
                /** @var static $rewrapped */
                $rewrapped = self::fromCons($this->hasher, $this->equalizer, $this->realized->withMeta($meta));

                return $rewrapped;
            }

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
        return SequentialEquality::equals($this, $other, $this->equalizer);
    }

    /**
     * @template TValue
     *
     * @param ArrayObject<int, TValue>                  $slots
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return self<TValue>|null
     */
    private static function fromSlotsAt(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        ArrayObject $slots,
        int $size,
        int $offset,
        ?PersistentMapInterface $meta = null,
    ): ?self {
        if ($offset >= $size) {
            return null;
        }

        $value = $slots[$offset];

        /** @var self<TValue> $result */
        $result = new self(
            $hasher,
            $equalizer,
            static fn(): Cons => new Cons(
                $hasher,
                $equalizer,
                $value,
                new self(
                    $hasher,
                    $equalizer,
                    static fn(): ?LazySeq => self::fromSlotsAt($hasher, $equalizer, $slots, $size, $offset + 1),
                ),
            ),
            $meta,
        );
        // The node keeps the value and is built once, so a held tail need not keep this element alive.
        unset($slots[$offset]);

        return $result;
    }

    /**
     * Frees the queued links one at a time. Dropping a link frees it, and the
     * cuts further down queue their own links. A throwing destructor restarts
     * the inner loop, which goes on with the queue as it stands.
     */
    private function drain(): ?Throwable
    {
        $fiber = Fiber::getCurrent();
        self::$burying = $fiber instanceof Fiber ? spl_object_id($fiber) : true;
        // This frame can be suspended mid-drain; holding the fiber here would
        // keep a dropped fiber alive until the cycle collector runs.
        unset($fiber);
        $error = null;
        try {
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
                    $error = $error instanceof Throwable ? ReleaseErrors::chain($error, $throwable) : $throwable;
                }
            }
        } finally {
            // Never back to an earlier owner: drains in two fibers can end in
            // either order, and a stale owner would queue links nobody drains.
            // A drain resumed after this nests one level per link, still flat.
            self::$burying = false;
            if (self::$graveyard !== []) {
                self::$settled = false;
            }
        }

        return $error;
    }

    /**
     * Marks the destructor pass, which comes after every shutdown function.
     * From then on a kept link may hang off an object whose destructor already
     * ran, which no longer stops the engine's recursion, so nothing drains the
     * queue. While seqs are still released, a shutdown function registered by
     * another may follow, so it registers itself again to stay last.
     */
    private static function markDestructorPass(): void
    {
        if (self::$releasedSinceMark) {
            self::$releasedSinceMark = false;
            register_shutdown_function(self::markDestructorPass(...));

            return;
        }

        self::$destructorPass = true;
    }

    private function settle(): void
    {
        if (!self::$hooked) {
            self::$hooked = true;
            // Registered on first use, so it runs before shutdown functions
            // registered later, whose releases then keep their links too. Not
            // from inside a shutdown function, to run after all of them: an
            // `exit()` in an earlier one would skip it, and the destructor
            // pass would empty seqs still in use.
            register_shutdown_function(static function (): void {
                self::$shuttingDown = true;
                self::$cutMask = 0;
                // Runs at least twice, so after the shutdown functions the
                // ones before it register.
                self::$releasedSinceMark = true;
                register_shutdown_function(self::markDestructorPass(...));
            });
        }

        if (self::$graveyard === []) {
            self::$settled = true;

            return;
        }

        // Links a dropped fiber left queued, or kept in a shutdown function:
        // building a seq is a cheap point to free them, so they do not wait
        // for the next long release. Not while another drain, a collection or
        // the destructor pass runs.
        if (self::$burying === false && !self::$destructorPass && !gc_status()['running']) {
            self::$settled = true;
            // Its errors wait for the next release, so they never cost this
            // build its seq.
            $error = $this->drain();
            if ($error instanceof Throwable) {
                self::$deferredError = self::$deferredError instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : $error;
            }
        }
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
                try {
                    $generator->next();
                    if (!$generator->valid()) {
                        return self::endOf($generator);
                    }
                } catch (Throwable $throwable) {
                    self::$generatorError = $throwable;

                    throw $throwable;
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
     *
     * A thunk that throws, or whose fiber is dropped while it runs, stays, so
     * the next read runs it again, as in Clojure. A generator thunk that threw
     * cannot run again: see {@see self::retryAfter()}.
     */
    private function realize(): mixed
    {
        $fn = $this->fn;
        if ($fn === null) {
            return $this->realized;
        }

        if ($fn instanceof self) {
            throw new LogicException(self::SELF_READ);
        }

        $this->fn = $this;
        try {
            $result = $fn();
            if ($result instanceof self && $result->fn !== null) {
                $result = $this->realizeNested($result);
            }

            $this->realized = $result;
            $this->fn = null;

            return $result;
        } finally {
            // A `finally`, not a `catch`: a dropped fiber unwinds without one.
            if ($this->fn === $this) {
                $this->fn = $this->retryAfter($fn);
            }
        }
    }

    /**
     * Realizes the seq a thunk returned, and any seq that one returns, iteratively
     * to avoid recursion. Each nested seq whose thunk is taken here gets the
     * final result too, so another holder of it does not read it as empty. If
     * one fails, it keeps its thunk, and the cells whose thunk already returned
     * resume at it.
     *
     * @param self<mixed> $result
     */
    private function realizeNested(self $result): mixed
    {
        $stolen = [];
        try {
            do {
                $next = $result->fn;
                if ($next === null || $next instanceof self) {
                    throw new LogicException(self::SELF_READ);
                }

                $nestedFn = $next;
                $result->fn = $result;
                $stolen[] = $result;
                $result = $nestedFn();
            } while ($result instanceof self && $result->fn !== null);

            foreach ($stolen as $nested) {
                $nested->fn = null;
                $nested->realized = $result;
            }

            return $result;
        } finally {
            $failed = $stolen === [] ? null : $stolen[count($stolen) - 1];
            if ($failed instanceof self && $failed->fn === $failed && isset($nestedFn)) {
                $failed->fn = $this->retryAfter($nestedFn);
                $resume = static fn(): self => $failed;
                array_pop($stolen);
                foreach ($stolen as $nested) {
                    $nested->fn = $resume;
                }

                $this->fn = $resume;
            }
        }
    }

    /**
     * The thunk a cell keeps after `$fn` failed: `$fn` itself, unless a
     * generator thunk threw. A generator that threw is closed, so that cell
     * fails for good: later reads throw a `RuntimeException` naming the
     * original error. Holding the original would tie the seq to its trace,
     * whose arguments often hold the seq's head: a cycle that keeps the chain
     * alive and that the collector frees recursively, crashing PHP on a long
     * one. Nor is it the previous error: PHP appends an error in flight to the
     * end of that chain, which would change the user's error.
     *
     * @param callable(): mixed $fn
     *
     * @return callable(): mixed
     */
    private function retryAfter(callable $fn): callable
    {
        $error = self::$generatorError;
        if (!$error instanceof Throwable) {
            return $fn;
        }

        self::$generatorError = null;
        $message = $error->getMessage() === self::INTERRUPTED
            ? self::INTERRUPTED
            : sprintf('A generator-backed seq failed on an earlier read with %s: %s', $error::class, $error->getMessage());

        return static function () use ($message): never {
            throw new RuntimeException($message);
        };
    }

    /**
     * The end of a generator seq. A generator that did not return was closed
     * when the fiber reading it was dropped: running it again reads nothing,
     * so that ends the seq with an error instead of cutting it short.
     *
     * @param Generator<mixed, mixed> $generator
     */
    private static function endOf(Generator $generator): null
    {
        try {
            $generator->getReturn();
        } catch (Exception) {
            throw new RuntimeException(self::INTERRUPTED);
        }

        return null;
    }
}

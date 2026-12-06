<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LinkedList;

use Fiber;
use NoDiscard;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\ReleaseErrors;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use SplDoublyLinkedList;
use Throwable;
use WeakMap;
use WeakReference;

use function array_pop;
use function gc_status;
use function register_shutdown_function;
use function spl_object_id;

/**
 * Every 1024th cell of a list. PHP frees an object chain recursively with no
 * stack guard, so this cell frees its tail in a loop and a long list cannot
 * overflow the C stack on release.
 *
 * Limits:
 * - A release still recurses through up to about 2048 cells, which needs about
 *   256 KB of C stack: a fiber with a smaller `fiber.stack_size` can crash.
 * - A list freed while the cycle collector runs, or freed later after it survived
 *   one, recurses through about 2048 cells plus one level per 1024 cells of length,
 *   so it can need more stack: freeing 1,000,000 such cells inside a fiber passed at
 *   a 384 KB `fiber.stack_size` and crashed at 320 KB.
 * - Once PHP's shutdown starts, tails are kept, never freed: memory stays held
 *   until the process exits.
 * - A tail left by a fiber dropped mid-release is freed by the next release or the
 *   next anchor built. A program that then builds only lists shorter than 1024
 *   holds it until it builds a long one.
 * - An element destructor's error from a drain that a list build ran is held for
 *   the next release of a long list, which then throws it: an unrelated release,
 *   possibly in another fiber. It is lost if the process ends before one.
 * - `exit()` inside a shutdown function skips the hook that marks shutdown, so
 *   PHP's destructor pass can then cut a long list still in use, and a
 *   destructor that runs later reads it short.
 *
 * @internal
 *
 * @template T
 *
 * @extends PersistentList<T>
 *
 * @psalm-suppress InvalidExtendClass the one subclass `@final` on PersistentList allows
 */
// @phpstan-ignore class.extendsFinalByPhpDoc (the one subclass `@final` on PersistentList allows)
final class ReleaseAnchorList extends PersistentList
{
    /** @var list<PersistentListInterface<mixed>> */
    private static array $graveyard = [];

    /**
     * Tails kept alive once shutdown starts, so a destructor that runs later still reads
     * the whole list. Never freed: the process is ending.
     *
     * @var list<PersistentListInterface<mixed>>
     */
    // @phpstan-ignore property.onlyWritten (only held, so the tails stay alive until exit)
    private static array $kept = [];

    /** False, or who drains the graveyard: true outside a fiber, else the fiber's id. */
    private static int|bool $burying = false;

    /** An element destructor's error from a drain that a list build ran, for the next release. */
    private static ?Throwable $deferredError = null;

    private static bool $shutdownHooked = false;

    private static bool $shuttingDown = false;

    /** @var SplDoublyLinkedList<self<mixed>>|null */
    private static ?SplDoublyLinkedList $noLink = null;

    /**
     * The anchor below a plain tail, so heads sharing one tail walk it once. Weak both ways:
     * a strong reference from here would keep the collector's garbage alive.
     *
     * @var WeakMap<object, false|WeakReference<object>>|null
     */
    private static ?WeakMap $anchorBelow = null;

    // After the inherited `rest`: PHP frees properties in declaration order, so `rest` stops at the anchor this holds.
    /**
     * The next anchor below, once a collection ran this destructor. PHP `==` and `<=>` skip
     * what an `SplDoublyLinkedList` holds, so a collected list still compares equal to a fresh
     * one. That is undocumented PHP behavior (`ArrayObject` and `SplObjectStorage` do compare
     * contents): `test_a_list_that_survived_a_collection_still_finds_its_key_in_sorted_collections`
     * fails if it changes.
     * `var_dump`, `print_r` and `serialize` leave it out, `unserialize` resets it and
     * `clone` copies it. Phel `=`, `hash` and `count` never read it.
     *
     * @var SplDoublyLinkedList<self<mixed>>|null
     */
    // @phpstan-ignore property.onlyWritten (only held, so the engine frees the tail anchor by anchor)
    private ?SplDoublyLinkedList $nextAnchor = null;

    public function __destruct()
    {
        // PHP also destructs lists that survive: every live object at shutdown, which a
        // later destructor can still read. Keep the tail whole and alive until exit.
        if (self::$shuttingDown) {
            self::$kept[] = $this->pop();
            return;
        }

        // During a collection another destructor in the same garbage can still read or save
        // the list, so leave it whole. This destructor is now spent: link the next anchor below.
        if (gc_status()['running']) {
            $cell = $this->anchorBelow($this->rest());
            if ($cell instanceof self) {
                /** @var SplDoublyLinkedList<self<mixed>> $link */
                $link = new SplDoublyLinkedList();
                $link->push($cell);
                $this->nextAnchor = $link;
            }

            return;
        }

        // Detached, or the engine recurses into the tail after this returns.
        self::$graveyard[] = $this->detachRest();
        if (self::isDrainingHere()) {
            return;
        }

        $error = self::drain();
        if (self::$deferredError instanceof Throwable) {
            $error = $error instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : self::$deferredError;
            self::$deferredError = null;
        }

        if ($error instanceof Throwable) {
            throw $error;
        }
    }

    /**
     * Writes the payload a list had before this property existed, so an older Phel reads it.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return $this->propertiesWithoutLink();
    }

    /**
     * A restored anchor's destructor is armed again: it must compare like a fresh anchor.
     * Not `__unserialize`: that runs after an element's own wakeup, which may read the list.
     */
    public function __wakeup(): void
    {
        $this->nextAnchor = self::noLink();
    }

    /**
     * The link reaches the same tail as `rest`, so dumping both would walk it twice per anchor.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->propertiesWithoutLink();
    }

    /**
     * @template TValue
     *
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     * @param TValue                                    $first
     * @param PersistentListInterface<TValue>           $rest
     *
     * @return self<TValue>
     */
    public static function anchor(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        ?PersistentMapInterface $meta,
        mixed $first,
        PersistentListInterface $rest,
        int $count,
        bool $isList,
    ): self {
        if (!self::$shutdownHooked) {
            self::$shutdownHooked = true;
            // Registered from a shutdown function, so it runs after the ones the program registered.
            register_shutdown_function(static function (): void {
                register_shutdown_function(static function (): void {
                    self::$shuttingDown = true;
                });
            });
        }

        $anchor = new self($hasher, $equalizer, $meta, $first, $rest, $count, $isList);
        $anchor->nextAnchor = self::noLink();

        // Tails left by a dropped fiber wait for a drain: building a long list is a cheap
        // point to run one. Its errors wait for the next release, so they never cost this
        // build its list.
        if (self::$graveyard !== [] && !self::$shuttingDown && !self::isDrainingHere() && !gc_status()['running']) {
            $error = self::drain();
            if ($error instanceof Throwable) {
                self::$deferredError = self::$deferredError instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : $error;
            }
        }

        return $anchor;
    }

    /**
     * @psalm-suppress MethodSignatureMismatch the one subclass `@final` on PersistentList allows
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function withMeta(?PersistentMapInterface $meta): static
    {
        $copy = parent::withMeta($meta);
        $copy->nextAnchor = self::noLink();

        return $copy;
    }

    /**
     * @return array<string, mixed>
     */
    private function propertiesWithoutLink(): array
    {
        $properties = (array) $this;
        unset($properties["\0" . self::class . "\0nextAnchor"]);

        return $properties;
    }

    /**
     * @param PersistentListInterface<mixed> $tail
     *
     * @return self<mixed>|null
     */
    private function anchorBelow(PersistentListInterface $tail): ?self
    {
        if ($tail instanceof self || !$tail instanceof PersistentList) {
            return $tail instanceof self ? $tail : null;
        }

        $known = self::$anchorBelow ??= new WeakMap();
        $found = $known[$tail] ?? null;
        if ($found !== null) {
            $anchor = $found === false ? null : $found->get();

            return $anchor instanceof self ? $anchor : null;
        }

        $cell = $tail->rest();
        while ($cell instanceof PersistentList && !$cell instanceof self) {
            $cell = $cell->rest();
        }

        $known[$tail] = $cell instanceof self ? WeakReference::create($cell) : false;

        return $cell instanceof self ? $cell : null;
    }

    /**
     * Shared by every unlinked anchor: a null would compare unequal to a link.
     *
     * @return SplDoublyLinkedList<self<mixed>>
     */
    private static function noLink(): SplDoublyLinkedList
    {
        return self::$noLink ??= new SplDoublyLinkedList();
    }

    private static function isDrainingHere(): bool
    {
        $owner = self::$burying;

        return $owner === true
            || ($owner !== false && ($fiber = Fiber::getCurrent()) instanceof Fiber && $owner === spl_object_id($fiber));
    }

    private static function drain(): ?Throwable
    {
        $fiber = Fiber::getCurrent();
        self::$burying = $fiber instanceof Fiber ? spl_object_id($fiber) : true;
        // A drain can be suspended with this frame; holding the fiber would keep it alive.
        unset($fiber);
        $error = null;
        try {
            // An element's destructor can throw: keep draining, so no tail is stranded.
            while (true) {
                try {
                    while (true) {
                        $rest = null;
                        if (self::$graveyard === []) {
                            break 2;
                        }

                        $rest = array_pop(self::$graveyard);
                    }
                } catch (Throwable $throwable) {
                    $error = $error instanceof Throwable ? ReleaseErrors::chain($error, $throwable) : $throwable;
                }
            }
        } finally {
            // Never back to an earlier owner: drains in two fibers can end in either order.
            self::$burying = false;
        }

        return $error;
    }
}

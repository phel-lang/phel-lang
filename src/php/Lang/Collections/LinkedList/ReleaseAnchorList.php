<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LinkedList;

use Error;
use Exception;
use Fiber;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;
use ReflectionProperty;
use Throwable;

use function array_pop;
use function gc_status;
use function register_shutdown_function;
use function spl_object_id;
use function usort;

/**
 * Every 1024th cell of a list. PHP frees an object chain recursively with no
 * stack guard, so this cell frees its tail in a loop and a long list cannot
 * overflow the C stack on release.
 *
 * Limits:
 * - A release still recurses through up to about 2048 cells, which needs about
 *   256 KB of C stack: a fiber with a smaller `fiber.stack_size` can crash.
 * - Once PHP's shutdown starts, tails are kept, never freed: memory stays held
 *   until the process exits.
 * - A tail kept during a cycle collection, or left by a fiber dropped mid-release,
 *   is freed by the next release or the next anchor built. A program that then
 *   builds only lists shorter than 1024 holds it until it builds a long one.
 * - PHP runs a destructor once. A long list in a garbage cycle through one of its
 *   own elements past its first anchor (beyond its first 1024 cells) has spent
 *   anchors after a collection, so a later collection or drain can recurse through
 *   it and crash, as the first collection did before this class existed. A list a
 *   destructor saves during a collection is one such case.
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
     * Tails kept whole, still attached to an anchor whose destructor already ran. PHP runs
     * a destructor once, so that anchor no longer stops the engine's recursion.
     *
     * @var list<PersistentListInterface<mixed>>
     */
    private static array $kept = [];

    /** False, or who drains the graveyard: true outside a fiber, else the fiber's id. */
    private static int|bool $burying = false;

    /** An element destructor's error from a drain that a list build ran, for the next release. */
    private static ?Throwable $deferredError = null;

    private static bool $shutdownHooked = false;

    private static bool $shuttingDown = false;

    public function __destruct()
    {
        // PHP also destructs lists that survive: every live object at shutdown, and cycle
        // members during collection, which another destructor can still read or save.
        // Keep the tail whole, and alive past this cell, for a later drain to free.
        if (self::$shuttingDown || gc_status()['running']) {
            self::$kept[] = $this->pop();
            return;
        }

        // Detached, or the engine recurses into the tail after this returns.
        self::$graveyard[] = $this->detachRest();
        if (self::isDrainingHere()) {
            return;
        }

        $error = self::drain();
        if (self::$deferredError instanceof Throwable) {
            $error = $error instanceof Throwable ? self::chain(self::$deferredError, $error) : self::$deferredError;
            self::$deferredError = null;
        }

        if ($error instanceof Throwable) {
            throw $error;
        }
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

        // Tails kept during a collection or by a dropped fiber wait for a drain: building
        // a long list is a cheap point to run one. Its errors wait for the next release,
        // so they never cost this build its list.
        if ((self::$kept !== [] || self::$graveyard !== []) && !self::$shuttingDown && !self::isDrainingHere() && !gc_status()['running']) {
            $error = self::drain();
            if ($error instanceof Throwable) {
                self::$deferredError = self::$deferredError instanceof Throwable ? self::chain(self::$deferredError, $error) : $error;
            }
        }

        return $anchor;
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
                            if (self::$kept === [] || gc_status()['running']) {
                                break 2;
                            }

                            self::queueKept();
                        }

                        $rest = array_pop(self::$graveyard);
                    }
                } catch (Throwable $throwable) {
                    $error = $error instanceof Throwable ? self::chain($error, $throwable) : $throwable;
                }
            }
        } finally {
            // Never back to an earlier owner: drains in two fibers can end in either order.
            self::$burying = false;
        }

        return $error;
    }

    /**
     * Queues kept tails longest first: freeing one then stops at the next shorter tail of
     * the same list, which is still kept, instead of recursing through the rest.
     */
    private static function queueKept(): void
    {
        $kept = self::$kept;
        self::$kept = [];
        usort($kept, static fn(PersistentListInterface $a, PersistentListInterface $b): int => $a->count() <=> $b->count());
        self::$graveyard = $kept;
    }

    /**
     * Returns `$first` with the links of `$later`'s chain that it does not hold yet
     * appended to the end of its `previous` chain, so no error is lost and the chain
     * never loops. `$later`'s chain is cut where it meets `$first`'s.
     */
    private static function chain(Throwable $first, Throwable $later): Throwable
    {
        $seen = [];
        $last = $first;
        for ($link = $first; $link instanceof Throwable; $link = $link->getPrevious()) {
            $seen[spl_object_id($link)] = true;
            $last = $link;
        }

        $tail = null;
        for ($link = $later; $link instanceof Throwable && !isset($seen[spl_object_id($link)]); $link = $link->getPrevious()) {
            $tail = $link;
        }

        if (!$tail instanceof Throwable) {
            return $first;
        }

        if ($tail->getPrevious() instanceof Throwable) {
            self::setPrevious($tail, null);
        }

        self::setPrevious($last, $later);

        return $first;
    }

    private static function setPrevious(Throwable $throwable, ?Throwable $previous): void
    {
        new ReflectionProperty($throwable instanceof Exception ? Exception::class : Error::class, 'previous')->setValue($throwable, $previous);
    }
}

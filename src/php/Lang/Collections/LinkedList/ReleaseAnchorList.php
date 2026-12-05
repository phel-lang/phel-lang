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

    /** False, or who drains the graveyard: true outside a fiber, else the fiber's id. */
    private static int|bool $burying = false;

    private static bool $shutdownHooked = false;

    private static bool $shuttingDown = false;

    public function __destruct()
    {
        // PHP also destructs lists that survive: every live object at shutdown, and cycle
        // members during collection, which another destructor can still read or save.
        // Keep the tail whole, and alive past this cell, for a later drain to free.
        if (self::$shuttingDown || gc_status()['running']) {
            self::$graveyard[] = $this->pop();
            return;
        }

        // Detached, or the engine recurses into the tail after this returns.
        self::$graveyard[] = $this->detachRest();
        if (!self::isDrainingHere()) {
            self::drain();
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
        // Tails kept during a collection or by a dropped fiber wait for a drain: building
        // a long list is a cheap point to run one.
        if (self::$graveyard !== [] && !self::$shuttingDown && !self::isDrainingHere() && !gc_status()['running']) {
            self::drain();
        }

        if (!self::$shutdownHooked) {
            self::$shutdownHooked = true;
            // Registered from a shutdown function, so it runs after the ones the program registered.
            register_shutdown_function(static function (): void {
                register_shutdown_function(static function (): void {
                    self::$shuttingDown = true;
                });
            });
        }

        return new self($hasher, $equalizer, $meta, $first, $rest, $count, $isList);
    }

    private static function isDrainingHere(): bool
    {
        $owner = self::$burying;

        return $owner === true
            || ($owner !== false && ($fiber = Fiber::getCurrent()) instanceof Fiber && $owner === spl_object_id($fiber));
    }

    private static function drain(): void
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
                    if ($error instanceof Throwable) {
                        self::appendPrevious($error, $throwable);
                    } else {
                        $error = $throwable;
                    }
                }
            }
        } finally {
            // Never back to an earlier owner: drains in two fibers can end in either order.
            self::$burying = false;
        }

        if ($error instanceof Throwable) {
            throw $error;
        }
    }

    /**
     * Puts a later error at the end of the first one's `previous` chain, so the drain
     * throws the first error and loses none.
     */
    private static function appendPrevious(Throwable $first, Throwable $later): void
    {
        $last = $first;
        for ($link = $first; $link instanceof Throwable; $link = $link->getPrevious()) {
            if ($link === $later) {
                return;
            }

            $last = $link;
        }

        for ($link = $later; $link instanceof Throwable; $link = $link->getPrevious()) {
            if ($link === $first) {
                return;
            }
        }

        new ReflectionProperty($last instanceof Exception ? Exception::class : Error::class, 'previous')->setValue($last, $later);
    }
}

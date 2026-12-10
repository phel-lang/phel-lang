<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Fiber;
use Phel\Lang\Collections\ReleaseErrors;
use Throwable;

use function array_pop;
use function gc_status;
use function register_shutdown_function;
use function spl_object_id;

/**
 * Each using class has its own queue and release draw.
 *
 * @internal
 */
trait ReleaseQueueTrait
{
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
}

<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Fiber;
use Generator;
use LogicException;
use Phel\Lang\Collections\ReleaseErrors;
use SplStack;
use Throwable;
use WeakMap;
use WeakReference;

use function array_pop;
use function gc_status;
use function register_shutdown_function;

/**
 * Holds the generator of about one in 64 seqs that
 * {@see ChunkedSeq::fromGenerator()} builds, until the seq is first read. A
 * generator holds the seq it reads from, often another unread generator seq,
 * and PHP frees such a nest recursively with no stack guard. When its seq is
 * freed, this moves the generator to a queue and frees it in a loop, so
 * releasing a deep nest of unread `take` or `drop` seqs recurses only through
 * the seqs between two anchors. The other seqs carry no destructor.
 *
 * Limits:
 * - Anchors fall 32 to 95 builds apart, so a nest built in one loop gets one at
 *   least every 95 levels. A loop that builds other generator seqs between two
 *   levels gets them at random, so the bound is statistical, not hard. A release
 *   recurses through the top run plus the longest run below it: with 0 to 400
 *   other builds per level, the worst measured was 1,519 levels over 200,000
 *   levels and 1,804 over 2,000,000 (longest single run 1,128). The shallowest
 *   crashes measured were 4,393 levels in a 2 MB fiber and about 2,240 in a 1 MB
 *   fiber (a `map` whose function closes over the seq), so the default 2 MB and
 *   1 MB fibers are safe, with a margin of 1.24 times at 1 MB; 512 KB holds only
 *   plain `take` and `drop` nests, and 256 KB does not when other seqs are built
 *   between levels.
 * - A read seq keeps its generator in a thunk, not here, so a deep nest of read
 *   seqs still frees recursively. Reading one that deep hits PHP's stack limit
 *   first.
 * - While the cycle collector runs, generators are kept and wait for the next
 *   release or the next anchor built. PHP runs a destructor once, so a nest in
 *   a garbage cycle has spent anchors after a collection and frees recursively,
 *   as before this class.
 * - Once the shutdown functions are done, generators are kept until the process
 *   ends. The mark that decides it waits while seqs are still built or released,
 *   so seqs released in a shutdown function that another one registered are freed
 *   as they go. A chain of shutdown functions whose first ones build no seq can
 *   still end the wait early: seqs released in a later one are then kept.
 * - An error thrown by a destructor during a drain that building an anchor ran
 *   waits for the next release, possibly in another fiber, and is lost if the
 *   process ends before one.
 * - A shutdown function registered before the first anchor can call `exit()`
 *   before the hook marks shutdown.
 * - A fatal error, such as running out of memory, skips destructors, so a deep
 *   nest still alive then is freed recursively at shutdown and can crash.
 *
 * @internal
 */
final class GeneratorReleaseAnchor
{
    /**
     * Generator seqs still to build before the next one that gets an anchor. Here, not
     * on `ChunkedSeq`, so the first build loads this class, not a later hot loop.
     */
    public static int $untilAnchor = 1;

    /** @var list<Generator<mixed, mixed>> */
    private static array $abandoned = [];

    /** @var list<Generator<mixed, mixed>> */
    private static array $kept = [];

    /** @var SplStack<Generator<mixed, mixed>>|null */
    private static ?SplStack $mainQueue = null;

    /** @var WeakMap<Fiber, WeakReference<SplStack<Generator<mixed, mixed>>>>|null */
    private static ?WeakMap $fiberQueues = null;

    private static ?Throwable $deferredError = null;

    private static bool $shutdownHooked = false;

    private static bool $shuttingDown = false;

    private static bool $destructorPass = false;

    private static bool $activeSinceMark = false;

    private static int $gapState = 0;

    /**
     * @param Generator<mixed, mixed>|null $generator
     */
    private function __construct(
        private ?Generator $generator,
    ) {}

    public function __destruct()
    {
        // PHP also destructs live anchors at shutdown, and cycle members during a
        // collection, which another destructor can still save. Keeping a second
        // reference takes nothing away, so it is safe on both.
        $generator = $this->generator;
        if (!$generator instanceof Generator) {
            return;
        }

        self::$activeSinceMark = true;
        if (self::$shuttingDown || gc_status()['running']) {
            self::$kept[] = $generator;

            return;
        }

        $queue = self::activeQueue();
        $outermost = !$queue instanceof SplStack;
        $queue ??= self::newQueue();
        $queue->push($generator);
        unset($generator);
        $this->generator = null;
        if (!$outermost) {
            return;
        }

        $error = self::drain($queue);
        if (self::$deferredError instanceof Throwable) {
            $error = $error instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : self::$deferredError;
            self::$deferredError = null;
        }

        if ($error instanceof Throwable) {
            throw $error;
        }
    }

    /**
     * @param Generator<mixed, mixed> $generator
     */
    public static function hold(Generator $generator): self
    {
        if (!self::$shutdownHooked) {
            self::$shutdownHooked = true;
            // Stop detaching generators before later shutdown callbacks can exit.
            register_shutdown_function(static function (): void {
                self::$shuttingDown = true;
                self::$activeSinceMark = true;
                register_shutdown_function(self::markShutdown(...));
            });
        }

        self::$activeSinceMark = true;
        // How many builds until the next anchor: 32 to 95, from the top bits of a
        // full-period generator. A fixed period could lock onto a loop that builds
        // that many seqs per nesting level and never anchor its nest.
        self::$gapState = (self::$gapState * 1103515245 + 12345) & 0x7FFFFFFF;
        self::$untilAnchor = 32 + (self::$gapState >> 25);

        // Generators kept during a collection or left by a dropped fiber wait for a drain.
        // Its errors wait for the next release, so they never cost this build its seq.
        if ((self::$kept !== [] || self::$abandoned !== []) && !self::$destructorPass && !self::activeQueue() instanceof SplStack && !gc_status()['running']) {
            $error = self::drain(self::newQueue());
            if ($error instanceof Throwable) {
                self::$deferredError = self::$deferredError instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : $error;
            }
        }

        return new self($generator);
    }

    /**
     * Hands the generator back for a first read, which keeps it in a thunk from
     * then on, so freeing this no longer frees it.
     *
     * @return Generator<mixed, mixed>
     */
    public function disarm(): Generator
    {
        $generator = $this->generator;
        if (!$generator instanceof Generator) {
            throw new LogicException('A release anchor was disarmed twice.');
        }

        $this->generator = null;

        return $generator;
    }

    /**
     * Marks PHP's destructor pass, which comes after every shutdown function. While
     * seqs are still built or released, a shutdown function another one registered
     * may follow, so this registers itself again to stay last.
     */
    private static function markShutdown(): void
    {
        if (self::$activeSinceMark) {
            self::$activeSinceMark = false;
            register_shutdown_function(self::markShutdown(...));

            return;
        }

        self::$destructorPass = true;
    }

    /**
     * @return SplStack<Generator<mixed, mixed>>|null
     */
    private static function activeQueue(): ?SplStack
    {
        $fiber = Fiber::getCurrent();

        return $fiber instanceof Fiber
            ? (self::$fiberQueues[$fiber] ?? null)?->get()
            : self::$mainQueue;
    }

    /**
     * @return SplStack<Generator<mixed, mixed>>
     */
    private static function newQueue(): SplStack
    {
        /** @var SplStack<Generator<mixed, mixed>> $queue */
        $queue = new SplStack();

        return $queue;
    }

    /**
     * @param SplStack<Generator<mixed, mixed>> $queue
     */
    private static function drain(SplStack $queue): ?Throwable
    {
        $fiber = Fiber::getCurrent();
        $inFiber = $fiber instanceof Fiber;
        if ($fiber instanceof Fiber) {
            self::$fiberQueues ??= new WeakMap();
            self::$fiberQueues[$fiber] = WeakReference::create($queue);
        } else {
            self::$mainQueue = $queue;
        }

        // A drain can be suspended with this frame; holding the fiber would keep it alive.
        unset($fiber);
        $error = null;
        try {
            // A destructor in the freed nest can throw: keep draining, so no generator is stranded.
            while (true) {
                try {
                    while (true) {
                        $generator = null;
                        if (!$queue->isEmpty()) {
                            $generator = $queue->pop();
                        } elseif (self::$abandoned !== []) {
                            $generator = array_pop(self::$abandoned);
                        } elseif (self::$kept !== [] && !gc_status()['running']) {
                            $generator = array_pop(self::$kept);
                        } else {
                            break 2;
                        }
                    }
                } catch (Throwable $throwable) {
                    $error = $error instanceof Throwable ? ReleaseErrors::chain($error, $throwable) : $throwable;
                }
            }

            $result = $error;
            $error = null;

            return $result;
        } finally {
            $fiber = Fiber::getCurrent();
            if ($fiber instanceof Fiber && self::$fiberQueues instanceof WeakMap) {
                unset(self::$fiberQueues[$fiber]);
            } elseif (!$inFiber) {
                self::$mainQueue = null;
            }

            unset($fiber);
            // Only a dropped fiber hands its queued work to another stack.
            while (!$queue->isEmpty()) {
                self::$abandoned[] = $queue->shift();
            }

            if ($error instanceof Throwable) {
                throw $error;
            }
        }
    }
}

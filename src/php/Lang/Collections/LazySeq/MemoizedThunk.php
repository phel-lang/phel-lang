<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Throwable;

use function assert;

/**
 * A wrapper around a thunk (nullary function) that memoizes its result.
 * This ensures the thunk is only invoked once, and subsequent calls return
 * the cached result. This is critical for maintaining persistence in lazy
 * sequences - multiple calls to cdr() on the same instance must return
 * consistent results even when the thunk closes over mutable state like generators.
 */
final class MemoizedThunk
{
    /** @var (callable(): mixed)|null The thunk to invoke (null after first invocation) */
    private $fn;

    /** @var bool Whether the thunk has been invoked */
    private bool $realized = false;

    /** @var mixed The memoized result of invoking the thunk */
    private mixed $result = null;

    /**
     * What the thunk threw. Rethrown on every later call: a generator behind
     * the thunk is closed by the throw, so running it again would read as an
     * empty rest instead of the error.
     */
    private ?Throwable $error = null;

    /**
     * @param callable(): mixed $fn The thunk to memoize
     */
    public function __construct(callable $fn)
    {
        $this->fn = $fn;
    }

    /**
     * Invokes the thunk if not already invoked, and returns the memoized result.
     *
     * @return mixed The result of invoking the thunk
     */
    public function invoke(): mixed
    {
        if (!$this->realized) {
            if ($this->error instanceof Throwable) {
                throw $this->error;
            }

            $fn = $this->fn;
            assert($fn !== null, 'Thunk must not be null before realization');
            try {
                $this->result = $fn();
            } catch (Throwable $throwable) {
                $this->error = $throwable;

                throw $throwable;
            }

            $this->realized = true;
            $this->fn = null; // Allow garbage collection
        }

        return $this->result;
    }
}

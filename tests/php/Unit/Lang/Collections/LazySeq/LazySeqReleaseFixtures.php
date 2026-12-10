<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use ArrayObject;
use Fiber;
use Generator;
use RuntimeException;
use Throwable;

trait LazySeqReleaseFixtures
{
    /**
     * @param ArrayObject<int, string> $log
     *
     * @return Generator<int, int|object>
     */
    private function ints(int $n, ArrayObject $log, ?object $last = null): Generator
    {
        for ($i = 0; $i < $n - 1; ++$i) {
            yield $i;
        }

        // The last element is the marker, so it is freed with the end of the
        // chain, not when the generator finishes. A given `$last` takes its
        // place, to close a cycle through the seq.
        yield $last ?? $this->marker($log);
    }

    /**
     * @param ArrayObject<int, string> $log
     *
     * @return Generator<int, int>
     */
    private function suspendOnRelease(ArrayObject $log): Generator
    {
        $marker = $this->marker($log);
        try {
            for ($i = 0; ; ++$i) {
                yield $i;
            }
        } finally {
            $log[] = 'suspended';
            Fiber::suspend();
            $log[] = 'resumed';
            unset($marker);
        }
    }

    /**
     * @param iterable<int, int> $source
     *
     * @return Generator<int, int>
     */
    private function mapInc(iterable $source): Generator
    {
        foreach ($source as $value) {
            yield $value + 1;
        }
    }

    /**
     * @param ArrayObject<int, string> $log
     */
    private function marker(ArrayObject $log): object
    {
        return new readonly class($log) {
            /**
             * @param ArrayObject<int, string> $log
             */
            public function __construct(private ArrayObject $log) {}

            public function __destruct()
            {
                $this->log[] = 'released';
            }
        };
    }

    private function bomb(string $message = 'boom', ?Throwable $cause = null): object
    {
        return new readonly class($message, $cause) {
            public function __construct(private string $message, private ?Throwable $cause) {}

            public function __destruct()
            {
                throw new RuntimeException($this->message, 0, $this->cause);
            }
        };
    }
}

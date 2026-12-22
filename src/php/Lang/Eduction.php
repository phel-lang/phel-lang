<?php

declare(strict_types=1);

namespace Phel\Lang;

use Generator;
use IteratorAggregate;
use Phel\Lang\Collections\SequentialEquality;

use function array_shift;
use function count;

/**
 * Holds a transducer plus a source collection. Each iteration applies the
 * transducer freshly to the source, yielding transformed values. No caching:
 * a second iteration re-runs the transducer chain from scratch.
 *
 * Constructed by phel.core/eduction.
 *
 * Sequential: equal to, and hashed like, an ordered collection of the
 * elements it yields. Each `equals()` or `hash()` re-runs the transducer, so
 * its side effects repeat, and hashing an infinite eduction never returns.
 * An eduction used as a key or compared more than once needs a repeatable
 * source and transducer: a generator source cannot be traversed twice.
 *
 * @implements IteratorAggregate<int, mixed>
 */
final class Eduction implements IteratorAggregate, EqualsInterface, HashableInterface
{
    /** @var callable(callable(mixed...): mixed): (callable(mixed...): mixed) */
    private $xform;

    /**
     * @param callable(callable(mixed...): mixed): (callable(mixed...): mixed) $xform transducer:
     *                                                                                takes the step fn and returns the wrapped step fn, which is then called with
     *                                                                                0, 1 or 2 arguments (init / completion / accumulation arities)
     * @param iterable<mixed>                                                  $coll
     */
    public function __construct(
        callable $xform,
        private readonly iterable $coll,
    ) {
        $this->xform = $xform;
    }

    public function getIterator(): Generator
    {
        $buffer = [];
        $step = ($this->xform)(static function (mixed ...$args) use (&$buffer): mixed {
            $count = count($args);
            if ($count === 0) {
                return null;
            }

            if ($count === 1) {
                return $args[0];
            }

            $buffer[] = $args[1];
            return $args[0];
        });

        $acc = null;
        foreach ($this->coll as $x) {
            $acc = $step($acc, $x);
            $stop = false;
            if ($acc instanceof Reduced) {
                $acc = $acc->deref();
                $stop = true;
            }

            yield from $this->drain($buffer);
            if ($stop) {
                $step($acc);
                yield from $this->drain($buffer);
                return;
            }
        }

        $step($acc);
        yield from $this->drain($buffer);
    }

    public function equals(mixed $other): bool
    {
        return SequentialEquality::equals($this, $other, TypeFactory::getInstance()->getEqualizer());
    }

    public function hash(): int
    {
        return TypeFactory::getInstance()->getHasher()->orderedHash($this);
    }

    /**
     * A transducer may keep the reducing function and call it while the
     * iterator is paused, so the buffer is checked again after each batch.
     * One item, the common case, is shifted off in place; a batch is detached
     * so the drain stays linear. Keys count up across batches as they did
     * with one shift loop; the first single item skips the counter, which
     * keeps the one-item-per-input case as cheap as before.
     *
     * @param list<mixed> $buffer
     *
     * @return Generator<int, mixed, mixed, void>
     */
    private function drain(array &$buffer): Generator
    {
        $key = 0;
        if (count($buffer) === 1) {
            yield array_shift($buffer);
            $key = 1;
        }

        while ($buffer !== []) {
            if (count($buffer) === 1) {
                yield $key++ => array_shift($buffer);
            } else {
                $key = yield from $this->drainBatch($buffer, $key);
            }
        }
    }

    /**
     * Each slot is unset before its value is yielded, so a consumed item is
     * freed while the rest of the batch drains.
     *
     * @param list<mixed> $buffer
     *
     * @return Generator<int, mixed, mixed, int>
     */
    private function drainBatch(array &$buffer, int $key): Generator
    {
        $items = $buffer;
        $buffer = [];
        $count = count($items);
        for ($i = 0; $i < $count; ++$i) {
            $item = $items[$i];
            unset($items[$i]);
            yield $key++ => $item;
        }

        return $key;
    }
}

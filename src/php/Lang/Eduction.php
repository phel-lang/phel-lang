<?php

declare(strict_types=1);

namespace Phel\Lang;

use Generator;
use IteratorAggregate;
use Phel\Lang\Collections\SequentialEquality;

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
     * @param list<mixed> $buffer
     */
    private function drain(array &$buffer): Generator
    {
        $items = $buffer;
        $buffer = [];
        $count = count($items);
        for ($i = 0; $i < $count; ++$i) {
            $item = $items[$i];
            unset($items[$i]);
            yield $item;
        }
    }
}

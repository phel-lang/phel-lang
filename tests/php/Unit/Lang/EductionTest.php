<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang;

use Phel\Lang\Eduction;
use Phel\Lang\Reduced;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakReference;

use function count;

final class EductionTest extends TestCase
{
    /**
     * Compares the CPU time of two sizes instead of a wall-clock bound, so a
     * loaded machine does not count. 4x the items cost about 4x when the drain
     * is linear and about 16x when it is quadratic. The small size repeats
     * until it spans 250 ms of CPU time, so a coarse CPU clock (15.6 ms ticks
     * on Windows) cannot round it to zero, and the large size repeats as often.
     */
    public function test_one_step_that_expands_to_many_items_drains_in_linear_time(): void
    {
        $repeats = 0;
        $start = $this->cpuMicroseconds();
        do {
            $this->drain(25_000);
            ++$repeats;
            $small = $this->cpuMicroseconds() - $start;
        } while ($small < 250_000);

        $start = $this->cpuMicroseconds();
        for ($i = 0; $i < $repeats; ++$i) {
            $this->drain(100_000);
        }

        $large = $this->cpuMicroseconds() - $start;

        self::assertLessThan(10.0, $large / $small);
    }

    public function test_a_yielded_item_is_released_while_the_rest_of_its_step_still_drains(): void
    {
        $eduction = new Eduction(
            static fn(callable $rf): callable => static function (mixed ...$args) use ($rf): mixed {
                if (count($args) < 2) {
                    return $rf(...$args);
                }

                $acc = $args[0];
                for ($i = 0; $i < 3; ++$i) {
                    $acc = $rf($acc, new stdClass());
                }

                return $acc;
            },
            [1],
        );

        $items = $eduction->getIterator();
        $first = WeakReference::create($items->current());
        $items->next();

        self::assertTrue($items->valid());
        self::assertNotInstanceOf(stdClass::class, $first->get());
    }

    public function test_an_item_emitted_while_paused_is_yielded_before_the_source_is_read_again(): void
    {
        $emit = null;
        $source = (static function (): iterable {
            yield 'first';
            throw new RuntimeException('source read again');
        })();
        $eduction = new Eduction(
            static function (callable $rf) use (&$emit): callable {
                $emit = $rf;

                return $rf;
            },
            $source,
        );

        $items = $eduction->getIterator();
        self::assertSame('first', $items->current());

        self::assertIsCallable($emit);
        $emit(null, 'late');
        $items->next();

        self::assertSame('late', $items->current());
    }

    public function test_items_keep_their_order_and_each_step_numbers_its_keys_from_zero(): void
    {
        $eduction = new Eduction($this->expandTo(2), ['a', 'b']);

        $pairs = [];
        foreach ($eduction as $key => $value) {
            $pairs[] = [$key, $value];
        }

        self::assertSame([[0, 'a1'], [1, 'a2'], [0, 'b1'], [1, 'b2']], $pairs);
    }

    public function test_reduced_stops_reading_the_source_after_yielding_what_the_step_buffered(): void
    {
        $read = [];
        $source = (static function () use (&$read): iterable {
            foreach (['a', 'b', 'c'] as $x) {
                $read[] = $x;
                yield $x;
            }
        })();

        $eduction = new Eduction($this->compose($this->expandTo(2), $this->takeItems(3)), $source);

        self::assertSame(['a1', 'a2', 'b1'], iterator_to_array($eduction, false));
        self::assertSame(['a', 'b'], $read);
    }

    public function test_completion_step_items_are_yielded_last(): void
    {
        $eduction = new Eduction($this->pairUp(), [1, 2, 3]);

        self::assertSame([[1, 2], [3]], iterator_to_array($eduction, false));
    }

    private function drain(int $items): void
    {
        $count = 0;
        foreach (new Eduction($this->expandTo($items), [1]) as $ignored) {
            ++$count;
        }

        self::assertSame($items, $count);
    }

    private function cpuMicroseconds(): int
    {
        $usage = getrusage();
        self::assertIsArray($usage);

        return $usage['ru_utime.tv_sec'] * 1_000_000 + $usage['ru_utime.tv_usec'];
    }

    /**
     * @return callable(callable): callable
     */
    private function expandTo(int $n): callable
    {
        return static fn(callable $rf): callable => static function (mixed ...$args) use ($rf, $n): mixed {
            if (count($args) < 2) {
                return $rf(...$args);
            }

            $acc = $args[0];
            for ($i = 1; $i <= $n; ++$i) {
                $acc = $rf($acc, $args[1] . $i);
                if ($acc instanceof Reduced) {
                    return $acc;
                }
            }

            return $acc;
        };
    }

    /**
     * @return callable(callable): callable
     */
    private function takeItems(int $n): callable
    {
        return static function (callable $rf) use ($n): callable {
            $left = $n;

            return static function (mixed ...$args) use ($rf, &$left): mixed {
                if (count($args) < 2) {
                    return $rf(...$args);
                }

                $acc = $rf($args[0], $args[1]);
                --$left;

                return $left <= 0 ? new Reduced($acc) : $acc;
            };
        };
    }

    /**
     * @return callable(callable): callable
     */
    private function pairUp(): callable
    {
        return static function (callable $rf): callable {
            $pending = [];

            return static function (mixed ...$args) use ($rf, &$pending): mixed {
                if ($args === []) {
                    return $rf();
                }

                if (count($args) === 1) {
                    $acc = $args[0];
                    if ($pending !== []) {
                        $acc = $rf($acc, $pending);
                        $pending = [];
                    }

                    return $rf($acc);
                }

                $pending[] = $args[1];
                if (count($pending) < 2) {
                    return $args[0];
                }

                $pair = $pending;
                $pending = [];

                return $rf($args[0], $pair);
            };
        };
    }

    /**
     * @return callable(callable): callable
     */
    private function compose(callable $outer, callable $inner): callable
    {
        return static fn(callable $rf): callable => $outer($inner($rf));
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang;

use Phel\Lang\Eduction;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

use function count;

/**
 * The two shapes a step's output takes: many items from one input, as
 * `(eduction (mapcat f) xs)` gives, and one item per input, as `map` gives.
 */
final class EductionBench
{
    private Eduction $eduction;

    private Eduction $identity;

    public function setUp(): void
    {
        $this->eduction = new Eduction(
            static fn(callable $rf): callable => static function (mixed ...$args) use ($rf): mixed {
                if (count($args) < 2) {
                    return $rf(...$args);
                }

                $acc = $args[0];
                for ($i = 0; $i < 5_000; ++$i) {
                    $acc = $rf($acc, $i);
                }

                return $acc;
            },
            [1],
        );
        $this->identity = new Eduction(static fn(callable $rf): callable => $rf, range(1, 5_000));
    }

    /**
     * @BeforeMethods("setUp")
     *
     * @Revs(10)
     *
     * @Iterations(5)
     */
    public function bench_drain_one_step_of_many_items(): int
    {
        $count = 0;
        foreach ($this->eduction as $ignored) {
            ++$count;
        }

        return $count;
    }

    /**
     * @BeforeMethods("setUp")
     *
     * @Revs(10)
     *
     * @Iterations(5)
     */
    public function bench_drain_one_item_per_input(): int
    {
        $count = 0;
        foreach ($this->identity as $ignored) {
            ++$count;
        }

        return $count;
    }
}

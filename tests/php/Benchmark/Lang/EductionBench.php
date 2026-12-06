<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang;

use Phel\Lang\Eduction;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

use function count;

/**
 * One input that a step expands to many items, as `(eduction (mapcat f) xs)`
 * does, so the whole cost is draining the buffer that step fills.
 */
final class EductionBench
{
    private Eduction $eduction;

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
}

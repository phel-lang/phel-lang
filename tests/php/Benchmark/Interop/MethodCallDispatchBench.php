<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Interop;

use ArrayObject;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

use function is_string;

/**
 * The two shapes the compiler emits for `(.m x args)` on a receiver of
 * unknown type. A call whose arguments hold no other such call takes the
 * ternary; one whose arguments do takes the callable form, which writes the
 * argument list once but allocates a closure per call. The ratio between the
 * two subjects is that closure's cost.
 *
 * @BeforeMethods("setUp")
 */
final class MethodCallDispatchBench
{
    private const int INNER = 32;

    private ArrayObject $receiver;

    public function setUp(): void
    {
        $this->receiver = new ArrayObject([1, 2, 3]);
    }

    /**
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_ternary_dispatch(): void
    {
        $t = $this->receiver;

        for ($i = 0; $i < self::INNER; ++$i) {
            is_string($t) ? $t::offsetExists($i) : $t->offsetExists($i);
        }
    }

    /**
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_callable_dispatch(): void
    {
        $t = $this->receiver;

        for ($i = 0; $i < self::INNER; ++$i) {
            (is_string($t) ? $t::offsetExists(...) : $t->offsetExists(...))($i);
        }
    }
}

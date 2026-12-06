<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Phel;

use Phel\Lang\Volatile;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

/**
 * A method call on a local bound to `new` (#4095).
 *
 * The local takes the class as its type, so the call compiles to `$v->deref()`
 * instead of the runtime dispatch `is_string($v) ? $v::deref() : $v->deref()`.
 * The saving lives in the emitted code, so the subject compiles a Phel `fn` in
 * build mode and loops inside it; the `_raw` twin is the PHP it comes down to.
 *
 * {@see CoreBenchCase} for the conventions every subject here follows.
 *
 * @BeforeMethods("setUp")
 */
final class CoreMethodCallBench extends CoreBenchCase
{
    /** @var callable */
    private $derefLoop;

    /**
     * @Revs(1000)
     */
    public function bench_method_call_on_new_binding(): void
    {
        ($this->derefLoop)(self::INNER);
    }

    /**
     * @Revs(1000)
     */
    public function bench_method_call_on_new_binding_raw(): void
    {
        $v = new Volatile(1);
        $c = 0;
        for ($i = 0; $i < self::INNER; ++$i) {
            $c += $v->deref();
        }
    }

    protected function setUpFixtures(): void
    {
        $this->derefLoop = $this->compileBuildModeFn(
            '(fn [n] (let [v (new Phel.Lang.Volatile 1)] (loop [i 0 c 0] (if (php/< i n) (recur (php/+ i 1) (php/+ c (.deref v))) c))))',
        );
    }
}

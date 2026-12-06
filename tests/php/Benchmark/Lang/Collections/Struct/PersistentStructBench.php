<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang\Collections\Struct;

use Phel\Lang\Keyword;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

/**
 * Every keyed subject uses the last field, so a per-key scan runs to the end.
 *
 * @BeforeMethods("setUp")
 */
final class PersistentStructBench
{
    private FiveFieldStruct $struct;

    private Keyword $lastKey;

    public function setUp(): void
    {
        $this->struct = new FiveFieldStruct(1, 2, 3, 4, 5);
        $this->lastKey = Keyword::create('e');
    }

    /**
     * `(.-e s)` reads a protected property, so it goes through `__get`.
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_struct_field_read(): void
    {
        $this->struct->e;
    }

    /**
     * `(get s :e)` and `(:e s)` go through `find`.
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_struct_get(): void
    {
        $this->struct->find($this->lastKey);
    }

    /**
     * `(assoc s :e v)` with a new value, so a fresh struct is built.
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_struct_put(): void
    {
        (void) $this->struct->put($this->lastKey, 6);
    }

    /**
     * Every `seq`, `reduce` or printing walk over a struct goes through
     * `getIterator`.
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_struct_iterate(): mixed
    {
        $last = null;
        foreach ($this->struct as $value) {
            $last = $value;
        }

        return $last;
    }
}

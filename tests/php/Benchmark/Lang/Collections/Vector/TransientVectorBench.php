<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang\Collections\Vector;

use Phel\Lang\Collections\Vector\TransientVector;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use PhpBench\Benchmark\Metadata\Annotations\Assert;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\ParamProviders;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

/**
 * `TransientVector` operation micro-benchmarks.
 *
 * Transients are mutable: `append` / `update` modify `$this->vector`
 * in place and then return it. Across the revolutions that means:
 *   - `bench_append` measures the amortised per-append cost of 1000
 *     sequential appends starting from the initial size, so the
 *     per-call number already includes the cost of crossing HAMT
 *     depth boundaries (size grows 16→1016 in the 'small' variant).
 *   - `bench_update` writes to a fixed slot every revolution, length stays
 *     constant, so the measurement is stable across revolutions.
 *   - `bench_count` / `bench_get` are read-only — no caveat.
 *
 * `@BeforeMethods` resets the vector at the start of each iteration,
 * so the 10 reported iterations are independent samples.
 *
 * Uses real `Hasher` / `Equalizer`; sizes cross the HAMT boundary
 * at 32 and 1024.
 */
final class TransientVectorBench
{
    private TransientVector $vector;

    private int $nextValue = 0;

    private int $updateIndex = 0;

    /**
     * The least comparable subject in the suite: it appends 1000 times from
     * the starting size, so `boundary` crosses the HAMT depth boundary while
     * the structure grows, and the per-call figure lands under a microsecond.
     * More revolutions would measure a bigger vector, so the iteration stays
     * short. At that scale the drift between the baseline half of the CI job
     * and the head half reported a 2x regression against code it had not
     * touched three runs running (#3312), so the budget is wider than the
     * default 25%.
     *
     * @BeforeMethods("setUpVector")
     *
     * @ParamProviders("provideSizes")
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     *
     * @Assert("mode(variant.time.avg) <= mode(baseline.time.avg) +/- 150%")
     */
    public function bench_append(): void
    {
        $this->vector->append($this->nextValue);
    }

    /**
     * @BeforeMethods("setUpVector")
     *
     * @ParamProviders("provideSizes")
     *
     * @Revs(10000)
     *
     * @Iterations(10)
     */
    public function bench_update(): void
    {
        $this->vector->update($this->updateIndex, 'new-value');
    }

    /**
     * @BeforeMethods("setUpVector")
     *
     * @ParamProviders("provideSizes")
     *
     * @Revs(10000)
     *
     * @Iterations(10)
     */
    public function bench_get(): void
    {
        $this->vector->get($this->updateIndex);
    }

    /**
     * @BeforeMethods("setUpVector")
     *
     * @ParamProviders("provideSizes")
     *
     * @Revs(25000)
     *
     * @Iterations(10)
     */
    public function bench_count(): void
    {
        $this->vector->count();
    }

    /**
     * @return iterable<string, array<string, int>>
     */
    public function provideSizes(): iterable
    {
        yield 'small' => ['size' => 16];
        yield 'medium' => ['size' => 128];
        yield 'boundary' => ['size' => 1024];
    }

    public function setUpVector(array $params): void
    {
        $size = $params['size'];

        $this->vector = TransientVector::empty(new Hasher(), new Equalizer());

        for ($i = 0; $i < $size; ++$i) {
            $this->vector->append($i);
        }

        $this->nextValue = $size;
        $this->updateIndex = intdiv($size, 2);
    }
}
